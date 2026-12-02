<?php

use Goldofiles\Config;
use Goldofiles\Files\UploadedFile;
use Goldofiles\Security\UnsafeFileException;
use Goldofiles\Security\ValidationException;
use Goldofiles\Security\Validator;

groupe('Validator — dépôts');

$dossier = sys_get_temp_dir() . '/goldofiles-tests-' . getmypid();
@mkdir($dossier, 0777, true);

register_shutdown_function(static function () use ($dossier): void {
    foreach (glob($dossier . '/*') ?: [] as $fichier) {
        @unlink($fichier);
    }

    @rmdir($dossier);
});

// Échantillons : un JPEG et un PNG valides de 1 × 1 pixel, et des leurres.
file_put_contents($dossier . '/vrai.jpg', base64_decode(
    '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0a'
    . 'HBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAA'
    . 'AAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q=='
));
file_put_contents($dossier . '/vrai.png', base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
));
file_put_contents($dossier . '/code.txt', '<?php echo "pwned"; ?>');
file_put_contents($dossier . '/page.txt', '<html><body><script>alert(1)</script></body></html>');
file_put_contents(
    $dossier . '/piege.svg',
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" onload="alert(1)">'
    . '<script>alert(2)</script><rect width="5" height="5" fill="#c31616"/></svg>'
);

$base = [
    'storage' => ['root' => $dossier, 'url' => '/media'],
    'auth' => static fn (): bool => true,
];

$depot = static fn (string $fichier, string $nomClient): UploadedFile => new UploadedFile(
    $nomClient,
    $dossier . '/' . $fichier,
    (int) filesize($dossier . '/' . $fichier)
);

test('accepte une image conforme et normalise son nom', static function () use ($base, $depot): void {
    $resultat = (new Validator(new Config($base)))->check($depot('vrai.jpg', 'Photo Vacances.JPG'), 'images');

    estIdentique('photo-vacances.jpg', $resultat->name);
    estIdentique('jpg', $resultat->extension);
    estVrai(!$resultat->isRewritten(), 'contenu non réécrit');
});

test('refuse un contenu dangereux sous une extension anodine', static function () use ($base, $depot): void {
    $validator = new Validator(new Config($base));

    leve(
        UnsafeFileException::class,
        static fn () => $validator->check($depot('code.txt', 'innocent.jpg'), 'images'),
        'PHP déguisé en JPEG'
    );

    leve(
        UnsafeFileException::class,
        static fn () => $validator->check($depot('page.txt', 'banniere.png'), 'images'),
        'HTML déguisé en PNG'
    );
});

test('refuse une extension exécutable', static function () use ($base, $depot): void {
    $validator = new Validator(new Config($base));

    leve(UnsafeFileException::class, static fn () => $validator->check($depot('code.txt', 'shell.php'), 'files'));
    leve(UnsafeFileException::class, static fn () => $validator->check($depot('code.txt', 'shell.phtml'), 'files'));
});

test('refuse un type d\'ouverture non déclaré', static function () use ($base, $depot): void {
    // Un type inconnu ne doit pas retomber silencieusement sur un type permissif.
    $validator = new Validator(new Config($base));

    leve(ValidationException::class, static fn () => $validator->check($depot('vrai.jpg', 'photo.jpg'), 'inconnu'));
});

test('refuse une image hors des dimensions admises', static function () use ($base, $dossier): void {
    // Un PNG dont l'en-tête annonce 25000 × 25000 pèse quelques octets et fait
    // tomber le processus à la génération de sa vignette : déni de service à
    // coût nul pour l'attaquant.
    $entete = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 25000, 25000) . "\x08\x06\x00\x00\x00";
    $entete .= pack('N', crc32(substr($entete, 12)));
    file_put_contents($dossier . '/bombe.png', $entete);

    $validator = new Validator(new Config($base));
    $file = new UploadedFile('bombe.png', $dossier . '/bombe.png', (int) filesize($dossier . '/bombe.png'));

    leve(ValidationException::class, static fn () => $validator->check($file, 'images'));
});

test('refuse un fichier trop volumineux', static function () use ($base, $depot): void {
    $validator = new Validator(new Config($base + ['upload' => ['max_size' => 10]]));

    $e = leve(ValidationException::class, static fn () => $validator->check($depot('vrai.jpg', 'photo.jpg'), 'images'));
    estVrai(str_contains($e->getMessage(), 'volumineux'), 'message explicite : ' . $e->getMessage());
});

groupe('Validator — politique SVG');

test('sanitize : le SVG est accepté et son contenu réécrit', static function () use ($base, $depot): void {
    $resultat = (new Validator(new Config($base)))->check($depot('piege.svg', 'icone.svg'), 'images');

    estVrai($resultat->isRewritten(), 'contenu réécrit');
    neContientPas((string) $resultat->contents, ['script', 'onload']);
});

test('deny : le SVG est refusé', static function () use ($base, $depot): void {
    $validator = new Validator(new Config($base + ['svg' => 'deny']));

    leve(ValidationException::class, static fn () => $validator->check($depot('piege.svg', 'icone.svg'), 'images'));
});

test('allow : le SVG passe tel quel', static function () use ($base, $depot): void {
    $resultat = (new Validator(new Config($base + ['svg' => 'allow'])))->check($depot('piege.svg', 'icone.svg'), 'images');

    estVrai(!$resultat->isRewritten(), 'contenu inchangé');
});
