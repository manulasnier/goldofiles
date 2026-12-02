#!/usr/bin/env php
<?php

/**
 * Fabrique l'archive de distribution du composant.
 *
 *   php _tools/build-paquet.php
 *
 * L'archive ne contient que ce qui sert à faire tourner Goldofiles chez le client.
 * Tout le reste — sources d'assets, outillage, tests, documentation, réglages
 * d'éditeur — reste dans le dépôt.
 *
 * Le principe retenu est une **liste blanche** : on énumère ce qui entre, pas
 * ce qui sort. Une liste d'exclusions laisse passer tout ce qu'on n'a pas
 * pensé à exclure, et le jour où un fichier de secrets apparaît à la racine, il
 * part chez le client. Ici, un fichier non listé n'entre pas, point.
 */

$racine = dirname(__DIR__);
$version = null;

require $racine . '/src/Version.php';

$version = Goldofiles\Version::NUMBER;

/**
 * Ce qui entre dans l'archive. Rien d'autre n'y entrera.
 *
 * @var list<string>
 */
$contenu = [
    'src',
    'views',
    'dist',
    'browse.php',
    'api.php',
    'upload.php',
    'config.example.php',
    'LICENSE',
];

/**
 * Fichiers dont l'absence rend l'archive inutilisable.
 *
 * Livrer un paquet sans ses assets compilés produit une médiathèque sans
 * style ni comportement, et le symptôme n'oriente pas vers la cause. Mieux
 * vaut refuser de fabriquer l'archive.
 *
 * @var list<string>
 */
$indispensables = [
    'dist/css/goldofiles.css',
    'dist/js/goldofiles.js',
    'dist/fonts/goldofiles-light.woff2',
    'dist/fonts/goldofiles-solid.woff2',
];

/**
 * Motifs jamais embarqués, même s'ils se trouvent sous un dossier listé.
 *
 * `config.php` est le point sensible : il porte les chemins du serveur et la
 * fonction d'authentification du projet. Il n'a rien à faire dans une archive
 * distribuée, et la liste blanche ne suffirait pas à l'écarter s'il était
 * déposé dans un dossier embarqué.
 *
 * @var list<string>
 */
$jamais = ['config.php', '.DS_Store', '.gitkeep'];

$echouer = static function (string $message): never {
    fwrite(STDERR, "\033[31mÉchec :\033[0m " . $message . "\n");

    exit(1);
};

if (!class_exists(ZipArchive::class)) {
    $echouer('l\'extension PHP « zip » est requise.');
}

foreach ($indispensables as $fichier) {
    if (!is_file($racine . '/' . $fichier)) {
        $echouer(
            "asset manquant : {$fichier}\n"
            . "  Compiler d'abord :  cd _dev && npm install && npm run build"
        );
    }
}

$dossierSortie = $racine . '/_build';
@mkdir($dossierSortie, 0755, true);

$archiveNom = "goldofiles-{$version}.zip";
$archiveChemin = $dossierSortie . '/' . $archiveNom;

@unlink($archiveChemin);

$zip = new ZipArchive();

if ($zip->open($archiveChemin, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    $echouer("création de l'archive impossible : {$archiveChemin}");
}

// Tout est rangé sous un dossier du nom du composant : décompresser dans un
// dossier existant ne disperse pas des fichiers à côté.
$prefixe = 'goldofiles/';

$fichiers = [];
$dossiers = [];

/**
 * Ajoute un fichier ou un dossier à l'archive, récursivement.
 */
$ajouter = static function (string $relatif) use (
    $racine,
    $zip,
    $prefixe,
    $jamais,
    &$fichiers,
    &$dossiers,
    &$ajouter,
    $echouer
): void {
    $absolu = $racine . '/' . $relatif;
    $nom = basename($relatif);

    if (in_array($nom, $jamais, true)) {
        return;
    }

    if (is_file($absolu)) {
        if (!$zip->addFile($absolu, $prefixe . $relatif)) {
            $echouer("ajout impossible : {$relatif}");
        }

        $fichiers[] = $relatif;

        return;
    }

    if (!is_dir($absolu)) {
        $echouer("introuvable : {$relatif}");
    }

    $dossiers[] = $relatif;
    $entrees = scandir($absolu) ?: [];

    foreach ($entrees as $entree) {
        if ($entree === '.' || $entree === '..') {
            continue;
        }

        $ajouter($relatif . '/' . $entree);
    }
};

foreach ($contenu as $element) {
    $ajouter($element);
}

// Protection du listing de répertoire. Elle compte d'autant plus ici qu'aucune
// protection du composant ne repose sur un .htaccess : certains hébergements
// imposent AllowOverride None.
$garde = "<?php\n\n// Protection contre le listing de répertoire.\n";

foreach (array_merge([''], $dossiers) as $dossier) {
    $chemin = $dossier === '' ? 'index.php' : $dossier . '/index.php';

    if (in_array($chemin, $fichiers, true)) {
        continue;
    }

    $zip->addFromString($prefixe . $chemin, $garde);
    $fichiers[] = $chemin;
}

$date = date('d/m/Y');
$zip->addFromString($prefixe . 'VERSION.txt', <<<TEXTE
    {$version}

    Goldofiles — gestionnaire de fichiers pour back-office
    Paquet fabriqué le {$date}

    Installation :
      1. copier ce dossier dans le back-office du projet
      2. copier config.example.php en config.php et l'adapter
      3. renseigner storage.root, storage.url et auth — les trois sont obligatoires

    Manu Lasnier — licence GPL-3.0-or-later
    TEXTE);

$fichiers[] = 'VERSION.txt';

if (!$zip->close()) {
    $echouer('fermeture de l\'archive impossible.');
}

// Contrôle a posteriori : on relit l'archive produite plutôt que de faire
// confiance à ce qu'on croit y avoir mis. Un fichier de configuration livré par
// erreur exposerait les chemins du serveur du projet.
$verification = new ZipArchive();
$verification->open($archiveChemin);

$indesirables = [];

for ($index = 0; $index < $verification->numFiles; $index++) {
    $nom = (string) $verification->getNameIndex($index);

    // La configuration locale est contrôlée par égalité stricte et non par
    // sous-chaîne. « src/Config.php » est la classe de configuration du
    // composant et doit être livrée ; un contrôle approximatif — a fortiori
    // insensible à la casse — la confondrait avec le fichier local et
    // refuserait une archive parfaitement valide.
    if ($nom === $prefixe . 'config.php') {
        $indesirables[] = $nom;

        continue;
    }

    foreach (['/tests/', '/_dev/', '/_tools/', '/_build/', '/.git'] as $motif) {
        if (str_contains($nom, $motif)) {
            $indesirables[] = $nom;
        }
    }
}

$verification->close();

if ($indesirables !== []) {
    @unlink($archiveChemin);
    $echouer("l'archive contenait des fichiers non distribuables :\n  " . implode("\n  ", $indesirables));
}

printf("Archive : _build/%s\n", $archiveNom);
printf("Version : %s\n", $version);
printf("Contenu : %d fichiers, %s\n", count($fichiers), formaterOctets((int) filesize($archiveChemin)));

printf("\nExclus : tests/, _dev/, _tools/, _build/, README.md, CHANGELOG.md, .editorconfig, .gitignore, config.php\n");

/**
 * Formate une taille en octets pour l'affichage.
 */
function formaterOctets(int $octets): string
{
    return $octets >= 1048576
        ? round($octets / 1048576, 1) . ' Mo'
        : round($octets / 1024) . ' Ko';
}
