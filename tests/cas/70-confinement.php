<?php

use Goldofiles\App;
use Goldofiles\Config;
use Goldofiles\Http\Request;

groupe('Confinement par type d\'ouverture');

$racine = sys_get_temp_dir() . '/goldofiles-confinement-' . getmypid();
@mkdir($racine . '/images/2026', 0777, true);
@mkdir($racine . '/documents', 0777, true);

register_shutdown_function(static function () use ($racine): void {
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

    $purge($racine);
});

$png = imagecreatetruecolor(40, 30);
imagefill($png, 0, 0, imagecolorallocate($png, 70, 77, 93));
imagepng($png, $racine . '/images/vue.png');
imagepng($png, $racine . '/images/2026/plan.png');
file_put_contents($racine . '/documents/notice.pdf', '%PDF-1.4 x');

$app = new App(new Config([
    'storage' => ['root' => $racine, 'url' => '/media'],
    'auth' => static fn (): bool => true,
    'types' => [
        'images' => ['extensions' => 'png jpg', 'root' => 'images'],
        'files' => ['extensions' => 'pdf', 'root' => 'documents'],
    ],
]));

$appel = static function (string $action, array $params, string $methode = 'GET') use ($app): array {
    $requete = new Request(
        $methode,
        $methode === 'GET' ? ['action' => $action] + $params : ['action' => $action],
        $methode === 'POST' ? $params + ['_csrf' => $app->csrf()->token()] : [],
    );

    return json_decode($app->handle($requete)->body(), true);
};

test('la racine du type devient la racine affichée', static function () use ($appel): void {
    $reponse = $appel('list', ['path' => '', 'type' => 'images']);

    estIdentique(true, $reponse['ok']);
    estIdentique('images', $reponse['data']['path'], 'chemin résolu vers la racine du type');
    estIdentique(['2026'], array_column($reponse['data']['dirs'], 'name'));
    estIdentique(['vue.png'], array_column($reponse['data']['files'], 'name'));
});

test('chaque type voit sa propre racine', static function () use ($appel): void {
    $documents = $appel('list', ['path' => '', 'type' => 'files']);

    estIdentique('documents', $documents['data']['path']);
    estIdentique(['notice.pdf'], array_column($documents['data']['files'], 'name'));
});

test('le dossier de l\'autre type est inaccessible', static function () use ($appel): void {
    // C'est le point de départ : en mode images on voyait le dossier des
    // documents, on pouvait y descendre, et le refus n'arrivait qu'au dépôt.
    $reponse = $appel('list', ['path' => 'documents', 'type' => 'images']);

    estIdentique(false, $reponse['ok']);
    estVrai(
        str_contains($reponse['feedback']['message'], 'accessible'),
        $reponse['feedback']['message']
    );
});

test('l\'arborescence latérale ne remonte pas au-dessus de la racine', static function () use ($appel): void {
    $arbre = $appel('list', ['path' => '', 'type' => 'images'])['data']['tree'];

    estIdentique(['2026'], array_column($arbre, 'name'), 'seuls les dossiers sous images/');
});

test('le fil d\'Ariane part de la racine du type', static function () use ($appel): void {
    $fil = $appel('list', ['path' => 'images/2026', 'type' => 'images'])['data']['breadcrumb'];

    estIdentique(['images', 'images/2026'], array_column($fil, 'path'));
    estIdentique('2026', $fil[1]['name']);
});

groupe('Confinement — opérations, pas seulement affichage');

test('le dépôt hors racine est refusé', static function () use ($appel): void {
    $reponse = $appel('upload', ['path' => 'documents', 'type' => 'images'], 'POST');

    estIdentique(false, $reponse['ok']);
});

test('la création de dossier hors racine est refusée', static function () use ($appel, $racine): void {
    $reponse = $appel('mkdir', ['path' => 'documents', 'name' => 'intrus', 'type' => 'images'], 'POST');

    estIdentique(false, $reponse['ok']);
    estVrai(!is_dir($racine . '/documents/intrus'), 'aucun dossier créé');
});

test('le renommage hors racine est refusé', static function () use ($appel, $racine): void {
    /*
     * Le point qui compte : confiner l'affichage sans confiner les opérations
     * donnerait une barrière décorative. Le chemin reste devinable, et une
     * mutation l'atteindrait sans rien rencontrer.
     */
    $reponse = $appel('rename', ['path' => 'documents/notice.pdf', 'name' => 'pirate.pdf', 'type' => 'images'], 'POST');

    estIdentique(false, $reponse['ok']);
    estVrai(is_file($racine . '/documents/notice.pdf'), 'le fichier garde son nom');
});

test('la suppression hors racine est refusée', static function () use ($appel, $racine): void {
    $reponse = $appel('delete', ['path' => 'documents/notice.pdf', 'type' => 'images'], 'POST');

    estIdentique(false, $reponse['ok']);
    estVrai(is_file($racine . '/documents/notice.pdf'), 'le fichier existe toujours');
});

test('le déplacement vers l\'autre racine est refusé', static function () use ($appel, $racine): void {
    $reponse = $appel('move', ['path' => 'images/vue.png', 'target' => 'documents', 'type' => 'images'], 'POST');

    estIdentique(false, $reponse['ok']);
    estVrai(is_file($racine . '/images/vue.png'), 'le fichier n\'a pas bougé');
});

groupe('Confinement — configuration');

test('les défauts confinent images/ et documents/', static function () use ($racine): void {
    // La racine de stockage ne contient que ces deux dossiers, et on ne voit
    // jamais au-dessus.
    $defauts = new App(new Config([
        'storage' => ['root' => $racine, 'url' => '/media'],
        'auth' => static fn (): bool => true,
    ]));

    $lister = static fn (string $type): array => json_decode(
        $defauts->handle(new Request('GET', ['action' => 'list', 'path' => '', 'type' => $type]))->body(),
        true
    );

    estIdentique('images', $lister('images')['data']['path']);
    estIdentique('documents', $lister('files')['data']['path']);
});

test('un type sans racine voit toute la médiathèque', static function () use ($racine): void {
    $ouvert = new App(new Config([
        'storage' => ['root' => $racine, 'url' => '/media'],
        'auth' => static fn (): bool => true,
        'types' => ['tout' => 'png pdf'],
    ]));

    $reponse = json_decode(
        $ouvert->handle(new Request('GET', ['action' => 'list', 'path' => '', 'type' => 'tout']))->body(),
        true
    );

    estIdentique('', $reponse['data']['path']);
    estIdentique(['documents', 'images'], array_column($reponse['data']['dirs'], 'name'));
});

test('la racine du type est créée si elle manque', static function () use ($racine): void {
    $app = new App(new Config([
        'storage' => ['root' => $racine, 'url' => '/media'],
        'auth' => static fn (): bool => true,
        'types' => ['neuf' => ['extensions' => 'png', 'root' => 'media-neuf']],
    ]));

    estVrai(!is_dir($racine . '/media-neuf'), 'absent au départ');

    $reponse = json_decode(
        $app->handle(new Request('GET', ['action' => 'list', 'path' => '', 'type' => 'neuf']))->body(),
        true
    );

    estIdentique(true, $reponse['ok']);
    estVrai(is_dir($racine . '/media-neuf'), 'créé au premier affichage');
});
