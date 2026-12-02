#!/usr/bin/env php
<?php

/**
 * Génère le sous-set d'icônes du composant et le LESS correspondant.
 *
 *   php _tools/build-icones.php
 *
 * Goldofiles est autonome : il embarque ses propres icônes plutôt que de dépendre
 * de la feuille du back-office, qu'il ne peut pas atteindre depuis son iframe.
 * Les icônes viennent de Tabler Icons (licence MIT), dont les polices complètes
 * pèsent plusieurs centaines de kilo-octets. Ce script n'extrait que les
 * glyphes déclarés dans _dev/icones.json, ce qui ramène le tout à quelques
 * kilo-octets.
 *
 * Le manifeste désigne chaque icône par son nom Tabler. Le point de code est lu
 * dans la feuille CSS livrée avec la police : il change d'une police à l'autre
 * pour une même icône, et le recopier à la main serait une source d'erreur.
 *
 * Le résultat est versionné dans dist/. Personne n'a besoin de cet outillage
 * pour installer ou faire tourner le composant — seulement pour modifier le
 * jeu d'icônes.
 *
 * Prérequis :
 *   - le paquet npm @tabler/icons-webfont : cd _dev && npm install
 *   - pyftsubset (paquet Python « fonttools ») :
 *
 *     python3 -m venv .venv
 *     .venv/bin/pip install fonttools brotli
 *     PYFTSUBSET=.venv/bin/pyftsubset php _tools/build-icones.php
 */

$racine = dirname(__DIR__);
$manifeste = $racine . '/_dev/icones.json';
$dossierTabler = $racine . '/_dev/node_modules/@tabler/icons-webfont/dist';
$dossierSources = $dossierTabler . '/fonts';
$dossierPolices = $racine . '/dist/fonts';
$fichierLess = $racine . '/_dev/less/_icones.less';

$pyftsubset = getenv('PYFTSUBSET') ?: 'pyftsubset';

/** Affiche un message et interrompt le script. */
$echouer = static function (string $message): never {
    fwrite(STDERR, "\033[31mÉchec :\033[0m " . $message . "\n");

    exit(1);
};

if (!is_file($manifeste)) {
    $echouer("manifeste introuvable : {$manifeste}");
}

$declaration = json_decode((string) file_get_contents($manifeste), true, 512, JSON_THROW_ON_ERROR);
$polices = $declaration['polices'];
$icones = $declaration['icones'];

if (!is_dir($dossierTabler)) {
    $echouer("Tabler Icons introuvable : {$dossierTabler}\n  Installer les dépendances : cd _dev && npm install");
}

// Points de code de chaque police, lus dans la feuille CSS qui l'accompagne.
$points = [];

foreach ($polices as $police => $reglages) {
    $css = (string) @file_get_contents($dossierTabler . '/' . $reglages['css']);
    preg_match_all('/\.ti-([a-z0-9-]+):before\s*\{\s*content:\s*"\\\\([0-9a-f]+)"/', $css, $trouves);
    $points[$police] = array_combine($trouves[1], $trouves[2]);
}

// Regroupe les points de code par police source : un appel de sous-set par
// fichier, pas un par icône.
$parPolice = [];

foreach ($icones as $nom => $icone) {
    $police = $icone['police'];

    if (!isset($polices[$police])) {
        $echouer("l'icône « {$nom} » référence la police inconnue « {$police} »");
    }

    $point = $points[$police][$icone['tabler']] ?? null;

    if ($point === null) {
        $echouer("l'icône Tabler « {$icone['tabler']} » n'existe pas dans la police « {$police} »");
    }

    $icones[$nom]['point'] = $point;
    $parPolice[$police][] = 'U+' . strtoupper($point);
}

@mkdir($dossierPolices, 0755, true);

$exigerCommande = static function (string $commande) use ($echouer): void {
    exec(escapeshellarg($commande) . ' --help 2>/dev/null', $sortie, $code);

    if ($code !== 0) {
        $echouer(
            "« {$commande} » est introuvable.\n"
            . "  Installer fonttools :\n"
            . "    python3 -m venv .venv && .venv/bin/pip install fonttools brotli\n"
            . "  puis relancer :\n"
            . "    PYFTSUBSET=.venv/bin/pyftsubset php _tools/build-icones.php"
        );
    }
};

$exigerCommande($pyftsubset);

echo "Sous-set des icônes\n";

$totalAvant = 0;
$totalApres = 0;

foreach ($parPolice as $police => $points) {
    $source = $dossierSources . '/' . $polices[$police]['source'];
    $cible = $dossierPolices . '/goldofiles-' . $police . '.woff2';

    if (!is_file($source)) {
        $echouer(
            "police source introuvable : {$source}\n"
            . '  Installer les dépendances : cd _dev && npm install'
        );
    }

    $commande = sprintf(
        '%s %s --unicodes=%s --flavor=woff2 --output-file=%s --no-hinting --desubroutinize 2>&1',
        escapeshellarg($pyftsubset),
        escapeshellarg($source),
        escapeshellarg(implode(',', $points)),
        escapeshellarg($cible)
    );

    exec($commande, $sortie, $code);

    if ($code !== 0 || !is_file($cible)) {
        $echouer("pyftsubset a échoué sur {$police} :\n  " . implode("\n  ", $sortie));
    }

    $avant = (int) filesize($source);
    $apres = (int) filesize($cible);
    $totalAvant += $avant;
    $totalApres += $apres;

    printf(
        "  %-8s %3d glyphes   %6s  ->  %6s  (%d %%)\n",
        $police,
        count($points),
        formaterOctets($avant),
        formaterOctets($apres),
        (int) round(100 - ($apres / $avant * 100))
    );
}

printf(
    "  %-8s %14s %6s  ->  %6s\n\n",
    'total',
    '',
    formaterOctets($totalAvant),
    formaterOctets($totalApres)
);

// ---------------------------------------------------------------------------
// LESS généré
// ---------------------------------------------------------------------------

$less = <<<LESS
    // FICHIER GÉNÉRÉ — NE PAS MODIFIER À LA MAIN
    // Source : _dev/icones.json — régénérer avec : php _tools/build-icones.php
    // Icônes : Tabler Icons, licence MIT — voir dist/fonts/LICENSE-tabler-icons.txt


    LESS;

foreach ($polices as $nom => $police) {
    if (!isset($parPolice[$nom])) {
        continue;
    }

    $less .= <<<LESS
        @font-face {
            font-family: "Goldofiles Icons";
            src: url("../fonts/goldofiles-{$nom}.woff2") format("woff2");
            font-style: normal;
            font-weight: {$police['poids']};
            font-display: block;
        }


        LESS;
}

$less .= <<<'LESS'
    .gof-i {
        display: inline-block;
        width: 1em;
        font-family: "Goldofiles Icons";
        font-style: normal;
        font-variant: normal;
        font-weight: 300;
        line-height: 1;
        text-align: center;
        text-rendering: auto;
        -webkit-font-smoothing: antialiased;
    }


    LESS;

foreach ($icones as $nom => $icone) {
    $poids = $polices[$icone['police']]['poids'];
    $less .= sprintf(
        ".gof-i-%s::before {\n    content: \"\\%s\";\n    font-weight: %d;\n}\n\n",
        $nom,
        $icone['point'],
        $poids
    );
}

file_put_contents($fichierLess, rtrim($less) . "\n");

// La licence MIT demande que la notice accompagne toute copie substantielle :
// le sous-set livré dans dist/ en est une.
copy($racine . '/_dev/node_modules/@tabler/icons-webfont/LICENSE', $dossierPolices . '/LICENSE-tabler-icons.txt');

printf("LESS généré : %s (%d icônes)\n", str_replace($racine . '/', '', $fichierLess), count($icones));

/**
 * Formate une taille en octets pour l'affichage.
 */
function formaterOctets(int $octets): string
{
    return $octets >= 1024
        ? round($octets / 1024) . ' Ko'
        : $octets . ' o';
}
