<?php

use Goldofiles\App;
use Goldofiles\Config;
use Goldofiles\Http\Request;
use Goldofiles\Update\GitHubClient;
use Goldofiles\Update\UpdateException;
use Goldofiles\Update\Updater;

groupe('Mise à jour du composant');

$base = sys_get_temp_dir() . '/goldofiles-maj-tests-' . getmypid();
@mkdir($base, 0777, true);

$purger = static function (string $dossier) use (&$purger): void {
    foreach (scandir($dossier) ?: [] as $entree) {
        if ($entree === '.' || $entree === '..') {
            continue;
        }

        $chemin = $dossier . '/' . $entree;
        is_dir($chemin) ? $purger($chemin) : @unlink($chemin);
    }

    @rmdir($dossier);
};

register_shutdown_function(static fn () => $purger($base));

/**
 * Faux client GitHub : sert une release et son archive sans réseau.
 */
$client = static function (string $tag, ?string $zip, ?string $digest = null, string $nomAsset = ''): GitHubClient {
    return new class ($tag, $zip, $digest, $nomAsset) extends GitHubClient {
        public function __construct(
            private readonly string $tag,
            private readonly ?string $zip,
            private readonly ?string $digest,
            private readonly string $nomAsset,
        ) {
            parent::__construct('test/test');
        }

        public function latestRelease(): array
        {
            $version = ltrim($this->tag, 'v');

            return [
                'tag_name' => $this->tag,
                'assets' => [[
                    'id' => 1,
                    'name' => $this->nomAsset !== '' ? $this->nomAsset : "goldofiles-{$version}.zip",
                    'digest' => $this->digest ?? ($this->zip === null ? null : 'sha256:' . hash('sha256', $this->zip)),
                ]],
            ];
        }

        public function downloadAsset(int $id): string
        {
            return (string) $this->zip;
        }
    };
};

/**
 * Archive au format de _tools/build-paquet.php.
 *
 * @param array<string, string> $fichiers
 */
$paquet = static function (string $version, array $fichiers = []) use ($base): string {
    $chemin = $base . '/paquet-' . bin2hex(random_bytes(4)) . '.zip';
    $zip = new ZipArchive();
    $zip->open($chemin, ZipArchive::CREATE);
    $zip->addFromString('goldofiles/src/Version.php', "<?php\nconst NUMBER = '{$version}';\n");

    foreach ($fichiers as $nom => $contenu) {
        $zip->addFromString($nom, $contenu);
    }

    $zip->close();
    $contenu = (string) file_get_contents($chemin);
    unlink($chemin);

    return $contenu;
};

/**
 * Installation factice : un composant 2.0.0 avec sa configuration.
 */
$installation = static function () use ($base): string {
    $dossier = $base . '/installe-' . bin2hex(random_bytes(4));
    mkdir($dossier . '/src', 0777, true);
    mkdir($dossier . '/ancien', 0777, true);
    file_put_contents($dossier . '/src/Version.php', "<?php\nconst NUMBER = '2.0.0';\n");
    file_put_contents($dossier . '/config.php', '<?php return ["projet" => true];');
    file_put_contents($dossier . '/browse.php', 'ancienne version');
    file_put_contents($dossier . '/ancien/retire.php', 'fichier disparu de la nouvelle version');

    return $dossier;
};

test('signale une version plus récente', static function () use ($client, $base): void {
    $etat = (new Updater($base, '2.0.0', $client('v2.1.0', null)))->verifier();

    estIdentique(['courante' => '2.0.0', 'derniere' => '2.1.0', 'disponible' => true], $etat);
});

test('ne propose rien quand la version est la même', static function () use ($client, $base): void {
    estIdentique(false, (new Updater($base, '2.1.0', $client('2.1.0', null)))->verifier()['disponible']);
});

test('remplace les fichiers, garde config.php et retire les obsolètes', static function () use ($client, $paquet, $installation): void {
    $dossier = $installation();
    $zip = $paquet('2.1.0', [
        'goldofiles/browse.php' => 'nouvelle version',
        'goldofiles/dist/js/goldofiles.js' => '// js',
    ]);

    $resultat = (new Updater($dossier, '2.0.0', $client('2.1.0', $zip)))->installer();

    estIdentique(['avant' => '2.0.0', 'apres' => '2.1.0'], $resultat);
    estIdentique('nouvelle version', file_get_contents($dossier . '/browse.php'));
    estIdentique('// js', file_get_contents($dossier . '/dist/js/goldofiles.js'));
    estIdentique('<?php return ["projet" => true];', file_get_contents($dossier . '/config.php'));
    estVrai(!file_exists($dossier . '/ancien'), 'le dossier obsolète doit disparaître');
});

test('refuse une copie de travail', static function () use ($client, $paquet, $installation): void {
    $dossier = $installation();
    mkdir($dossier . '/_dev');

    leve(UpdateException::class, static function () use ($dossier, $client, $paquet): void {
        (new Updater($dossier, '2.0.0', $client('2.1.0', $paquet('2.1.0'))))->installer();
    });

    estIdentique('ancienne version', file_get_contents($dossier . '/browse.php'));
});

test('refuse une archive dont l\'empreinte ne correspond pas', static function () use ($client, $paquet, $installation): void {
    $dossier = $installation();
    $zip = $paquet('2.1.0', ['goldofiles/browse.php' => 'altéré']);

    leve(UpdateException::class, static function () use ($dossier, $client, $zip): void {
        (new Updater($dossier, '2.0.0', $client('2.1.0', $zip, 'sha256:' . str_repeat('0', 64))))->installer();
    });

    estIdentique('ancienne version', file_get_contents($dossier . '/browse.php'));
});

test('refuse une archive sans empreinte publiée', static function () use ($client, $paquet, $installation): void {
    $dossier = $installation();

    leve(UpdateException::class, static function () use ($dossier, $client, $paquet): void {
        (new Updater($dossier, '2.0.0', $client('2.1.0', $paquet('2.1.0'), '')))->installer();
    });
});

test('refuse une entrée qui sort du dossier', static function () use ($client, $paquet, $installation, $base): void {
    $dossier = $installation();
    $zip = $paquet('2.1.0', ['goldofiles/../evade.php' => '<?php // hors du composant']);

    leve(UpdateException::class, static function () use ($dossier, $client, $zip): void {
        (new Updater($dossier, '2.0.0', $client('2.1.0', $zip)))->installer();
    });

    estVrai(!file_exists(dirname($dossier) . '/evade.php'), 'rien ne doit être écrit hors du composant');
});

test('refuse une archive qui écraserait config.php', static function () use ($client, $paquet, $installation): void {
    $dossier = $installation();
    $zip = $paquet('2.1.0', ['goldofiles/config.php' => '<?php return [];']);

    leve(UpdateException::class, static function () use ($dossier, $client, $zip): void {
        (new Updater($dossier, '2.0.0', $client('2.1.0', $zip)))->installer();
    });

    estIdentique('<?php return ["projet" => true];', file_get_contents($dossier . '/config.php'));
});

test('refuse une archive d\'une autre version que la release', static function () use ($client, $paquet, $installation): void {
    $dossier = $installation();

    leve(UpdateException::class, static function () use ($dossier, $client, $paquet): void {
        (new Updater($dossier, '2.0.0', $client('2.1.0', $paquet('2.0.9'))))->installer();
    });
});

test('refuse une release sans l\'archive de distribution', static function () use ($client, $paquet, $installation): void {
    $dossier = $installation();

    leve(UpdateException::class, static function () use ($dossier, $client, $paquet): void {
        (new Updater($dossier, '2.0.0', $client('2.1.0', $paquet('2.1.0'), null, 'source.zip')))->installer();
    });
});

groupe('Mise à jour — actions');

// Un tableau vide remplacerait les défauts au lieu de s'y fusionner : on
// n'écrit la clé que si le cas de test a quelque chose à y mettre.
$configuration = static fn (array $update) => new Config(array_filter([
    'storage' => ['root' => $base, 'url' => '/media'],
    'auth' => static fn (): bool => true,
    'update' => $update,
]));

test('l\'installation exige POST', static function () use ($configuration, $client, $base): void {
    $app = new App($configuration([]), new Updater($base, '2.0.0', $client('2.1.0', null)));
    $reponse = json_decode($app->handle(new Request('GET', ['action' => 'update']))->body(), true);

    estIdentique(false, $reponse['ok']);
});

test('l\'installation exige le jeton CSRF', static function () use ($configuration, $client, $base): void {
    $app = new App($configuration([]), new Updater($base, '2.0.0', $client('2.1.0', null)));
    $reponse = json_decode($app->handle(new Request('POST', ['action' => 'update']))->body(), true);

    estIdentique(false, $reponse['ok']);
});

test('la vérification est refusée si la mise à jour est désactivée', static function () use ($configuration, $client, $base): void {
    $app = new App($configuration(['enabled' => false]), new Updater($base, '2.0.0', $client('2.1.0', null)));
    $reponse = json_decode($app->handle(new Request('GET', ['action' => 'version']))->body(), true);

    estIdentique(false, $reponse['ok']);
    estIdentique(false, $app->updateAvailable());
});

test('la vérification renvoie les deux versions', static function () use ($configuration, $client, $base): void {
    $app = new App($configuration([]), new Updater($base, '2.0.0', $client('2.1.0', null)));
    $reponse = json_decode($app->handle(new Request('GET', ['action' => 'version']))->body(), true);

    estIdentique(true, $reponse['ok']);
    estIdentique('2.1.0', $reponse['data']['derniere']);
});

test('la copie de travail n\'affiche pas le bouton', static function () use ($configuration): void {
    estIdentique(false, (new App($configuration([])))->updateAvailable());
});

test('un dépôt mal écrit est refusé à la configuration', static function () use ($base): void {
    leve(InvalidArgumentException::class, static fn () => new Config([
        'storage' => ['root' => $base, 'url' => '/media'],
        'auth' => static fn (): bool => true,
        'update' => ['repository' => 'https://github.com/x/y'],
    ]));
});
