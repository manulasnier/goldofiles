<?php

use Goldofiles\App;
use Goldofiles\Config;
use Goldofiles\Http\Request;

groupe('Actions — parcours et CRUD');

$racine = sys_get_temp_dir() . '/goldofiles-actions-' . getmypid();
@mkdir($racine . '/photos/2026', 0777, true);
@mkdir($racine . '/.goldofiles-cache/ab', 0777, true);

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

$png = static function (int $l, int $h): string {
    $image = imagecreatetruecolor($l, $h);
    imagefill($image, 0, 0, imagecolorallocate($image, 70, 77, 93));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
};

file_put_contents($racine . '/photos/vue.png', $png(200, 100));
file_put_contents($racine . '/photos/2026/plan.png', $png(50, 50));
file_put_contents($racine . '/photos/note.pdf', '%PDF-1.4 x');
file_put_contents($racine . '/.goldofiles-cache/ab/abcd.webp', 'cache');

// Types déclarés sans racine : ces cas portent sur le parcours et le CRUD,
// le confinement par type a sa propre série.
$app = new App(new Config([
    'storage' => ['root' => $racine, 'url' => '/media'],
    'auth' => static fn (): bool => true,
    'types' => [
        'images' => 'png jpg svg',
        'files' => 'png jpg svg pdf csv docx',
    ],
]));

/**
 * Exécute une action et retourne la charge JSON décodée.
 *
 * Les requêtes POST portent le jeton CSRF, sans quoi elles seraient refusées
 * avant d'atteindre l'action — le contrôle est fail-closed.
 */
$appel = static function (string $action, array $params = [], string $methode = 'GET') use ($app): array {
    $requete = new Request(
        $methode,
        $methode === 'GET' ? ['action' => $action] + $params : ['action' => $action],
        $methode === 'POST' ? $params + ['_csrf' => $app->csrf()->token()] : [],
    );

    return json_decode($app->handle($requete)->body(), true);
};

test('liste un dossier, dossiers et fichiers séparés et triés', static function () use ($appel): void {
    $reponse = $appel('list', ['path' => 'photos', 'type' => 'files']);

    estIdentique(true, $reponse['ok']);
    estIdentique(['2026'], array_column($reponse['data']['dirs'], 'name'));
    estIdentique(['note.pdf', 'vue.png'], array_column($reponse['data']['files'], 'name'));
});

test('filtre les fichiers selon le type d\'ouverture', static function () use ($appel): void {
    // Ouvrir la médiathèque depuis le bouton « image » de CKEditor et y voir
    // des PDF n'aide personne.
    $reponse = $appel('list', ['path' => 'photos', 'type' => 'images']);

    estIdentique(['vue.png'], array_column($reponse['data']['files'], 'name'));
});

test('masque le cache des vignettes', static function () use ($appel): void {
    $reponse = $appel('list', ['path' => '']);

    estIdentique([], array_values(array_filter(
        array_column($reponse['data']['dirs'], 'name'),
        static fn (string $nom): bool => str_starts_with($nom, '.')
    )), 'aucune entrée masquée dans la liste');
});

test('refuse de descendre dans le cache des vignettes', static function () use ($appel): void {
    $reponse = $appel('list', ['path' => '.goldofiles-cache']);

    estIdentique(false, $reponse['ok']);
    estIdentique('error', $reponse['feedback']['level']);
});

test('construit le fil d\'Ariane', static function () use ($appel): void {
    $reponse = $appel('list', ['path' => 'photos/2026']);

    estIdentique(['', 'photos', 'photos/2026'], array_column($reponse['data']['breadcrumb'], 'path'));
});

test('crée, renomme puis supprime un dossier', static function () use ($appel): void {
    $creation = $appel('mkdir', ['path' => '', 'name' => 'Nouveau Dossier !'], 'POST');

    estIdentique(true, $creation['ok']);
    estIdentique('nouveau-dossier', $creation['data']['dir']['name'], 'nom normalisé à la création');
    estIdentique('success', $creation['feedback']['level']);

    $renommage = $appel('rename', ['path' => 'nouveau-dossier', 'name' => 'archives'], 'POST');
    estIdentique('archives', $renommage['data']['node']['name']);

    $suppression = $appel('delete', ['path' => 'archives'], 'POST');
    estIdentique(true, $suppression['ok']);
    estVrai(str_contains($suppression['feedback']['message'], 'supprimé'), 'message de confirmation');
});

test('refuse un dossier dont le nom est déjà pris', static function () use ($appel): void {
    $reponse = $appel('mkdir', ['path' => '', 'name' => 'photos'], 'POST');

    estIdentique(false, $reponse['ok']);
    estVrai(str_contains($reponse['feedback']['message'], 'existe déjà'), $reponse['feedback']['message']);
});

groupe('Actions — gardes');

test('refuse une action mutante reçue en GET', static function () use ($appel): void {
    // La liste des actions mutantes décide, pas la méthode reçue : une action
    // atteinte en GET est refusée, pas exécutée sans contrôle CSRF.
    $reponse = $appel('delete', ['path' => 'photos/note.pdf']);

    estIdentique(false, $reponse['ok']);
    estVrai(file_exists(sys_get_temp_dir() . '/goldofiles-actions-' . getmypid() . '/photos/note.pdf'), 'fichier intact');
});

test('refuse une action mutante sans jeton CSRF', static function () use ($app, $racine): void {
    // Sans ce contrôle, une page tierce visitée par une personne connectée au
    // back-office déclenche une suppression à son insu : le navigateur envoie
    // ses cookies de session avec la requête. KCFinder était explicitement
    // exclu de la protection CSRF.
    $requete = new Request('POST', ['action' => 'delete'], ['path' => 'photos/note.pdf']);
    $reponse = json_decode($app->handle($requete)->body(), true);

    estIdentique(false, $reponse['ok']);
    estVrai(file_exists($racine . '/photos/note.pdf'), 'le fichier n\'a pas été supprimé');
});

test('refuse un jeton CSRF qui n\'est pas le bon', static function () use ($app, $racine): void {
    $requete = new Request('POST', ['action' => 'delete'], [
        'path' => 'photos/note.pdf',
        '_csrf' => str_repeat('0', 64),
    ]);

    estIdentique(false, json_decode($app->handle($requete)->body(), true)['ok']);
    estVrai(file_exists($racine . '/photos/note.pdf'), 'le fichier n\'a pas été supprimé');
});

test('refuse de changer l\'extension par un renommage', static function () use ($appel): void {
    /*
     * Sans cette garde, la liste blanche du dépôt se contourne en deux temps :
     * déposer « charge.txt », accepté, puis le renommer « charge.php ».
     * KCFinder avait dû ajouter denyExtensionRename pour la même raison.
     */
    $reponse = $appel('rename', ['path' => 'photos/note.pdf', 'name' => 'note.php'], 'POST');

    estIdentique(false, $reponse['ok']);
    estVrai(
        str_contains($reponse['feedback']['message'], 'extension'),
        $reponse['feedback']['message']
    );
});

test('refuse de déplacer un dossier dans lui-même', static function () use ($appel): void {
    $reponse = $appel('move', ['path' => 'photos', 'target' => 'photos/2026'], 'POST');

    estIdentique(false, $reponse['ok']);
    estVrai(str_contains($reponse['feedback']['message'], 'lui-même'), $reponse['feedback']['message']);
});

test('refuse de déposer vers un dossier inexistant', static function () use ($appel, $racine): void {
    /*
     * Régression. writeStream() garantit son dossier parent par un mkdir
     * récursif : sans ce contrôle, déposer vers « a/b/c » créait trois dossiers
     * au passage, et contournait donc la permission dirs.create — qui peut être
     * refusée alors que le dépôt est autorisé.
     */
    $reponse = $appel('upload', ['path' => 'inexistant/sous-dossier', 'type' => 'images'], 'POST');

    estIdentique(false, $reponse['ok']);
    estVrai(!is_dir($racine . '/inexistant'), 'aucun dossier créé au passage');
});

test('refuse de déplacer vers un dossier inexistant', static function () use ($appel): void {
    $reponse = $appel('move', ['path' => 'photos/note.pdf', 'target' => 'nulle-part'], 'POST');

    estIdentique(false, $reponse['ok']);
});

test('refuse une action inconnue', static function () use ($appel): void {
    estIdentique(false, $appel('nimportequoi')['ok']);
});

test('refuse tout quand le contrôle d\'accès dit non', static function () use ($racine): void {
    $ferme = new App(new Config([
        'storage' => ['root' => $racine, 'url' => '/media'],
        'auth' => static fn (): bool => false,
    ]));

    $reponse = json_decode($ferme->handle(new Request('GET', ['action' => 'list']))->body(), true);

    estIdentique(false, $reponse['ok']);
    estVrai(str_contains($reponse['feedback']['message'], 'accès'), $reponse['feedback']['message']);
});

test('respecte les permissions désactivées en configuration', static function () use ($racine): void {
    $lectureSeule = new App(new Config([
        'storage' => ['root' => $racine, 'url' => '/media'],
        'auth' => static fn (): bool => true,
        'types' => ['images' => 'png jpg svg', 'files' => 'png jpg svg pdf'],
        'permissions' => ['dirs' => ['create' => false]],
    ]));

    $requete = new Request(
        'POST',
        ['action' => 'mkdir'],
        ['path' => '', 'name' => 'test', '_csrf' => $lectureSeule->csrf()->token()]
    );

    $reponse = json_decode($lectureSeule->handle($requete)->body(), true);

    estIdentique(false, $reponse['ok']);
    estVrai(str_contains($reponse['feedback']['message'], 'désactiv'), $reponse['feedback']['message']);
});

groupe('Actions — vignettes et aperçus');

test('expose une URL de vignette pour les images seulement', static function () use ($appel): void {
    $fichiers = $appel('list', ['path' => 'photos', 'type' => 'files'])['data']['files'];
    $parNom = array_column($fichiers, null, 'name');

    estVrai($parNom['vue.png']['thumbUrl'] !== null, 'vignette pour l\'image');
    estIdentique(null, $parNom['note.pdf']['thumbUrl'], 'pas de vignette pour le PDF');
    estVrai(str_contains($parNom['vue.png']['thumbUrl'], 'action=thumb'), 'URL vers le point d\'entrée');
});

test('sert la vignette avec les en-têtes qui empêchent son exécution', static function () use ($app): void {
    $reponse = $app->handle(new Request('GET', ['action' => 'thumb', 'path' => 'photos/vue.png']));
    $entetes = $reponse->headers();

    estIdentique(200, $reponse->status());
    estIdentique('nosniff', $entetes['X-Content-Type-Options']);
    estVrai(str_contains($entetes['Content-Security-Policy'], 'sandbox'), 'CSP sandbox');
    estVrai(str_starts_with($entetes['Content-Type'], 'image/'), $entetes['Content-Type']);
});

test('formate tailles et dates en français', static function () use ($appel): void {
    $fichiers = array_column($appel('list', ['path' => 'photos'])['data']['files'], null, 'name');

    estVrai(str_ends_with($fichiers['note.pdf']['sizeLabel'], ' o'), $fichiers['note.pdf']['sizeLabel']);
    estVrai(
        (bool) preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#', $fichiers['note.pdf']['dateLabel']),
        $fichiers['note.pdf']['dateLabel']
    );
});
