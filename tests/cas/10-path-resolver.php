<?php

use Goldofiles\Files\InvalidPathException;
use Goldofiles\Files\PathResolver;

groupe('PathResolver — noms créés');

test('normalise accents, majuscules et espaces', static function (): void {
    estIdentique('photo-vacances.jpg', PathResolver::segment('Photo Vacances.JPG'));
    estIdentique('ete-2026.jpg', PathResolver::segment('Été 2026.JPG'));
    estIdentique('aeuf-pate.pdf', PathResolver::segment('æuf & pâté.pdf'));
});

test('réduit les extensions multiples à une seule', static function (): void {
    // Le vecteur d'exécution derrière un AddHandler mal configuré. La
    // protection est ici, pas dans un .htaccess.
    estIdentique('note-php.jpg', PathResolver::segment('note.php.jpg'));
    estIdentique('archive-tar.gz', PathResolver::segment('archive.tar.gz'));
    estIdentique('x-php-php.png', PathResolver::segment('x.php.php.png'));
});

test('applique la sémantique de basename', static function (): void {
    estIdentique('passwd', PathResolver::segment('../../etc/passwd'));
    estIdentique('photo.jpg', PathResolver::segment('C:\\Users\\test\\photo.JPG'));
});

test('neutralise les fichiers cachés et les noms réservés', static function (): void {
    estIdentique('htaccess', PathResolver::segment('.htaccess'));
    estIdentique('fichier-con.txt', PathResolver::segment('CON.txt'));
    estIdentique('sans-nom', PathResolver::segment('...'));
    estIdentique('sans-nom', PathResolver::segment(''));
});

test('tronque sans perdre l\'extension', static function (): void {
    $resultat = PathResolver::segment(str_repeat('a', 300) . '.jpeg');
    estVrai(strlen($resultat) <= 120, 'longueur ' . strlen($resultat));
    estVrai(str_ends_with($resultat, '.jpeg'), 'extension conservée');
});

groupe('PathResolver — chemins de navigation');

test('normalise sans altérer les noms existants', static function (): void {
    estIdentique('photos/2026', PathResolver::path('/photos/2026/'));
    estIdentique('photos/2026', PathResolver::path('photos/./2026'));
    estIdentique('', PathResolver::path(''));
});

test('laisse passer accents et majuscules des dossiers existants', static function (): void {
    // KCFinder tournait avec _normalizeFilenames à false : un projet migré
    // arrive avec « Photos/Été 2025 ». Refuser rendrait sa médiathèque
    // inaccessible.
    estIdentique('Photos/Été 2025', PathResolver::path('Photos/Été 2025'));
});

test('refuse les remontées et les caractères de contrôle', static function (): void {
    leve(InvalidPathException::class, static fn () => PathResolver::path('photos/../../etc'));
    leve(InvalidPathException::class, static fn () => PathResolver::path("photos/\x01x"));
    leve(InvalidPathException::class, static fn () => PathResolver::path("photos/\0/x"));
    leve(InvalidPathException::class, static fn () => PathResolver::path('a/...'));
});

test('borne la profondeur', static function (): void {
    leve(InvalidPathException::class, static fn () => PathResolver::path(implode('/', array_fill(0, 20, 'a'))));
});
