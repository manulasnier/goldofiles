<?php

use Goldofiles\Config;
use Goldofiles\Files\ThumbnailException;
use Goldofiles\Files\Thumbnailer;
use Goldofiles\Storage\LocalStorage;

groupe('Thumbnailer');

$racine = sys_get_temp_dir() . '/goldofiles-vignettes-' . getmypid();
@mkdir($racine, 0777, true);

register_shutdown_function(static function () use ($racine): void {
    $purge = static function (string $dossier) use (&$purge): void {
        foreach (glob($dossier . '/{,.}*', GLOB_BRACE) ?: [] as $entree) {
            if (str_ends_with($entree, '/.') || str_ends_with($entree, '/..')) {
                continue;
            }

            is_dir($entree) ? $purge($entree) : @unlink($entree);
        }

        @rmdir($dossier);
    };

    $purge($racine);
});

/** Fabrique une image PNG réelle de la taille demandée. */
$fabrique = static function (string $nom, int $largeur, int $hauteur) use ($racine): void {
    $image = imagecreatetruecolor($largeur, $hauteur);
    imagefill($image, 0, 0, imagecolorallocate($image, 180, 110, 100));
    imagepng($image, $racine . '/' . $nom);

};

$fabrique('paysage.png', 400, 200);
$fabrique('portrait.png', 200, 400);

file_put_contents(
    $racine . '/dessin.svg',
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>'
);
file_put_contents($racine . '/note.pdf', '%PDF-1.4 contenu');

$storage = new LocalStorage($racine, '/media');
$config = new Config([
    'storage' => ['root' => $racine, 'url' => '/media'],
    'auth' => static fn (): bool => true,
    'thumbnails' => ['width' => 100, 'height' => 100],
]);
$thumbnailer = new Thumbnailer($storage, $config);

test('redimensionne sans déformer et sans agrandir', static function () use ($thumbnailer): void {
    $paysage = $thumbnailer->render('paysage.png');
    $taille = getimagesizefromstring($paysage->contents);

    estIdentique(100, $taille[0], 'largeur bornée');
    estIdentique(50, $taille[1], 'hauteur proportionnelle');

    $portrait = $thumbnailer->render('portrait.png');
    $taille = getimagesizefromstring($portrait->contents);

    estIdentique(50, $taille[0], 'largeur proportionnelle');
    estIdentique(100, $taille[1], 'hauteur bornée');
});

test('met la vignette en cache et la resert', static function () use ($thumbnailer, $fabrique): void {
    // Fichier dédié : réutiliser paysage.png ferait dépendre ce test de
    // l'ordre d'exécution, le cache étant déjà rempli par le test précédent.
    $fabrique('cache.png', 300, 150);

    $premiere = $thumbnailer->render('cache.png');
    $seconde = $thumbnailer->render('cache.png');

    estVrai(!$premiere->fromCache, 'première génération');
    estVrai($seconde->fromCache, 'seconde lecture depuis le cache');
    estIdentique($premiere->contents, $seconde->contents, 'contenu identique');
});

test('invalide le cache quand le fichier source change', static function () use ($thumbnailer, $fabrique): void {
    // Même nom, dimensions différentes : la clé de cache intègre la taille et
    // la date de modification, l'ancienne vignette ne doit pas être resservie.
    $avant = $thumbnailer->render('paysage.png');

    sleep(1);
    $fabrique('paysage.png', 300, 300);

    $apres = $thumbnailer->render('paysage.png');

    estVrai(!$apres->fromCache, 'vignette régénérée');

    $taille = getimagesizefromstring($apres->contents);
    estIdentique(100, $taille[1], 'nouvelles proportions');
    estVrai($avant->contents !== $apres->contents, 'contenu différent');
});

test('invalide le cache quand les réglages changent', static function () use ($storage, $racine): void {
    $petites = new Thumbnailer($storage, new Config([
        'storage' => ['root' => $racine, 'url' => '/media'],
        'auth' => static fn (): bool => true,
        'thumbnails' => ['width' => 40, 'height' => 40],
    ]));

    $taille = getimagesizefromstring($petites->render('portrait.png')->contents);

    estIdentique(40, $taille[1], 'la nouvelle taille est appliquée, pas la vignette en cache');
});

test('sert le SVG tel quel, sans le rasteriser', static function () use ($thumbnailer): void {
    $vignette = $thumbnailer->render('dessin.svg');

    estIdentique('image/svg+xml', $vignette->mime);
    estVrai(str_contains($vignette->contents, '<svg'), 'contenu SVG');
});

test('refuse un aperçu pour un type non image', static function () use ($thumbnailer): void {
    estVrai(!$thumbnailer->supports('pdf'), 'le PDF n\'est pas prévisualisable');
    leve(ThumbnailException::class, static fn () => $thumbnailer->render('note.pdf'));
});

test('refuse de décoder une image trop grande pour la mémoire', static function () use ($thumbnailer, $racine): void {
    /*
     * Cas réel de la migration : ce fichier n'est jamais passé par le dépôt,
     * il était déjà là. Son en-tête annonce 30 000 × 30 000 pixels, soit 3,6 Go
     * une fois décompressé — l'afficher ferait tomber le processus.
     */
    $entete = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 30000, 30000) . "\x08\x06\x00\x00\x00";
    $entete .= pack('N', crc32(substr($entete, 12)));
    file_put_contents($racine . '/heritee.png', $entete);

    $e = leve(ThumbnailException::class, static fn () => $thumbnailer->render('heritee.png'));
    estVrai(str_contains($e->getMessage(), 'trop grande'), 'message : ' . $e->getMessage());
});

groupe('Thumbnailer — purge du cache');

$purgeRacine = sys_get_temp_dir() . '/goldofiles-purge-' . getmypid();
@mkdir($purgeRacine . '/images/lot', 0777, true);

register_shutdown_function(static function () use ($purgeRacine): void {
    $purge = static function (string $dossier) use (&$purge): void {
        foreach (scandir($dossier) ?: [] as $entree) {
            if ($entree === '.' || $entree === '..') {
                continue;
            }

            $chemin = $dossier . '/' . $entree;
            is_dir($chemin) ? $purge($chemin) : @unlink($chemin);
        }

        @rmdir($dossier);
    };

    $purge($purgeRacine);
});

$imageDe = static function (string $chemin): void {
    $image = imagecreatetruecolor(120, 80);
    imagefill($image, 0, 0, imagecolorallocate($image, 70, 77, 93));
    imagejpeg($image, $chemin);
};

$imageDe($purgeRacine . '/images/vue.jpg');
$imageDe($purgeRacine . '/images/lot/plan.jpg');

$appPurge = new Goldofiles\App(new Goldofiles\Config([
    'storage' => ['root' => $purgeRacine, 'url' => '/media'],
    'auth' => static fn (): bool => true,
    'types' => ['images' => ['extensions' => 'jpg', 'root' => 'images']],
]));

/** Compte les fichiers présents dans le cache, à toute profondeur. */
$entreesCache = static function () use ($purgeRacine): int {
    $total = 0;
    $parcourir = static function (string $dossier) use (&$parcourir, &$total): void {
        foreach (glob($dossier . '/*') ?: [] as $entree) {
            is_dir($entree) ? $parcourir($entree) : $total++;
        }
    };

    if (is_dir($purgeRacine . '/.goldofiles-cache')) {
        $parcourir($purgeRacine . '/.goldofiles-cache');
    }

    return $total;
};

$requete = static function (string $action, array $params, string $methode = 'GET') use ($appPurge): array {
    return json_decode($appPurge->handle(new Goldofiles\Http\Request(
        $methode,
        $methode === 'GET' ? ['action' => $action] + $params : ['action' => $action],
        $methode === 'POST' ? $params + ['_csrf' => $appPurge->csrf()->token()] : [],
    ))->body(), true);
};

test('le cache reflète l\'arborescence réelle', static function () use ($appPurge, $purgeRacine): void {
    $appPurge->handle(new Goldofiles\Http\Request('GET', [
        'action' => 'thumb', 'path' => 'images/vue.jpg', 'type' => 'images',
    ]));

    estVrai(
        is_dir($purgeRacine . '/.goldofiles-cache/images/vue.jpg'),
        'le miroir du chemin existe — c\'est lui qui rend la purge possible'
    );
});

test('supprimer un fichier retire sa vignette', static function () use ($requete, $entreesCache, $appPurge): void {
    $appPurge->handle(new Goldofiles\Http\Request('GET', [
        'action' => 'thumb', 'path' => 'images/vue.jpg', 'type' => 'images',
    ]));

    $avant = $entreesCache();
    estVrai($avant > 0, 'une vignette est en cache');

    $reponse = $requete('delete', ['path' => 'images/vue.jpg', 'type' => 'images'], 'POST');

    estIdentique(true, $reponse['ok']);
    estIdentique($avant - 1, $entreesCache(), 'l\'entrée orpheline a été retirée');
});

test('supprimer un dossier emporte les vignettes de sa descendance', static function () use ($requete, $entreesCache, $appPurge): void {
    $appPurge->handle(new Goldofiles\Http\Request('GET', [
        'action' => 'thumb', 'path' => 'images/lot/plan.jpg', 'type' => 'images',
    ]));

    estVrai($entreesCache() > 0, 'vignette du fichier imbriqué en cache');

    $reponse = $requete('delete', ['path' => 'images/lot', 'type' => 'images'], 'POST');

    estIdentique(true, $reponse['ok']);
    estIdentique(0, $entreesCache(), 'la suppression récursive emporte tout le sous-arbre du cache');
});

test('remplacer une image ne laisse pas de variante orpheline', static function () use ($purgeRacine, $imageDe, $appPurge): void {
    /*
     * Le cas que la purge des opérations ne couvre pas : une image remplacée
     * par FTP, rsync ou un script du projet ne déclenche aucune action de la
     * médiathèque. Sans ménage à la génération, chaque remplacement laissait
     * une variante de plus, indéfiniment.
     */
    $imageDe($purgeRacine . '/images/remplace.jpg');

    $vignette = static fn () => $appPurge->handle(new Goldofiles\Http\Request('GET', [
        'action' => 'thumb', 'path' => 'images/remplace.jpg', 'type' => 'images',
    ]));

    $compter = static fn (): int => count(
        glob($purgeRacine . '/.goldofiles-cache/images/remplace.jpg/*') ?: []
    );

    $vignette();
    estIdentique(1, $compter(), 'une variante après la première génération');

    for ($tour = 0; $tour < 2; $tour++) {
        sleep(1);
        $imageDe($purgeRacine . '/images/remplace.jpg');
        $vignette();
    }

    estIdentique(1, $compter(), 'toujours une seule variante après deux remplacements');
});

test('un refus de suppression ne purge rien', static function () use ($purgeRacine, $entreesCache, $imageDe): void {
    $imageDe($purgeRacine . '/images/garde.jpg');

    $lectureSeule = new Goldofiles\App(new Goldofiles\Config([
        'storage' => ['root' => $purgeRacine, 'url' => '/media'],
        'auth' => static fn (): bool => true,
        'types' => ['images' => ['extensions' => 'jpg', 'root' => 'images']],
        'permissions' => ['files' => ['delete' => false]],
    ]));

    $lectureSeule->handle(new Goldofiles\Http\Request('GET', [
        'action' => 'thumb', 'path' => 'images/garde.jpg', 'type' => 'images',
    ]));

    $avant = $entreesCache();

    $reponse = json_decode($lectureSeule->handle(new Goldofiles\Http\Request(
        'POST',
        ['action' => 'delete'],
        ['path' => 'images/garde.jpg', 'type' => 'images', '_csrf' => $lectureSeule->csrf()->token()],
    ))->body(), true);

    estIdentique(false, $reponse['ok'], 'suppression refusée');
    estIdentique($avant, $entreesCache(), 'le cache est intact');
    estVrai(is_file($purgeRacine . '/images/garde.jpg'), 'le fichier aussi');
});
