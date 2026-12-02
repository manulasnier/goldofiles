<?php

/**
 * Lanceur de la suite de tests.
 *
 *   php tests/run.php
 *
 * Code de sortie 0 si tout passe, 1 sinon — utilisable tel quel en intégration
 * continue.
 */

require_once __DIR__ . '/bootstrap.php';

$fichiers = glob(__DIR__ . '/cas/*.php') ?: [];
sort($fichiers);

foreach ($fichiers as $fichier) {
    require $fichier;
}

$echecs = $GLOBALS['goldofiles_echecs'];
$total = $GLOBALS['goldofiles_total'];

echo "\n", str_repeat('─', 60), "\n";

if ($echecs === []) {
    printf("\033[32m%d tests, aucun échec.\033[0m\n", $total);

    exit(0);
}

printf("\033[31m%d tests, %d échec(s) :\033[0m\n", $total, count($echecs));

foreach ($echecs as $echec) {
    printf("  %s / %s\n    %s\n", $echec['groupe'], $echec['nom'], $echec['message']);
}

exit(1);
