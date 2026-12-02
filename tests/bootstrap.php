<?php

/**
 * Harnais de test minimal.
 *
 * Pas de PHPUnit : Goldofiles n'a aucune dépendance Composer, et en ajouter une
 * pour la seule suite de tests obligerait chaque poste à installer un vendor/
 * avant de pouvoir vérifier le composant. Le besoin tient en trois fonctions.
 *
 * Lancement : php tests/run.php
 */

require_once __DIR__ . '/../src/Autoload.php';

// Avant toute sortie : les cas de test qui exercent la protection CSRF ont
// besoin d'une session, et session_start() échoue dès qu'un octet est émis.
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

/** @var array<int, array{groupe: string, nom: string, message: string}> */
$GLOBALS['goldofiles_echecs'] = [];
$GLOBALS['goldofiles_total'] = 0;
$GLOBALS['goldofiles_groupe'] = '';

/**
 * Ouvre un groupe de tests.
 */
function groupe(string $nom): void
{
    $GLOBALS['goldofiles_groupe'] = $nom;
    echo "\n\033[1m", $nom, "\033[0m\n";
}

/**
 * Exécute un cas de test. Toute exception non rattrapée est un échec.
 */
function test(string $nom, callable $cas): void
{
    $GLOBALS['goldofiles_total']++;

    try {
        $cas();
        echo "  \033[32m✓\033[0m ", $nom, "\n";
    } catch (Throwable $e) {
        echo "  \033[31m✗\033[0m ", $nom, "\n    ", $e->getMessage(), "\n";
        $GLOBALS['goldofiles_echecs'][] = [
            'groupe' => $GLOBALS['goldofiles_groupe'],
            'nom' => $nom,
            'message' => $e->getMessage(),
        ];
    }
}

/**
 * @throws Exception
 */
function estIdentique(mixed $attendu, mixed $obtenu, string $precision = ''): void
{
    if ($attendu !== $obtenu) {
        throw new Exception(sprintf(
            '%sattendu %s, obtenu %s',
            $precision === '' ? '' : $precision . ' : ',
            var_export($attendu, true),
            var_export($obtenu, true)
        ));
    }
}

/**
 * @throws Exception
 */
function estVrai(bool $condition, string $precision = ''): void
{
    if (!$condition) {
        throw new Exception($precision === '' ? 'condition fausse' : $precision);
    }
}

/**
 * Vérifie qu'une chaîne ne contient aucun des motifs interdits.
 *
 * @param list<string> $motifs
 * @throws Exception
 */
function neContientPas(string $sujet, array $motifs, string $precision = ''): void
{
    foreach ($motifs as $motif) {
        if (stripos($sujet, $motif) !== false) {
            throw new Exception(sprintf(
                '%s« %s » ne devrait pas subsister dans : %s',
                $precision === '' ? '' : $precision . ' : ',
                $motif,
                $sujet
            ));
        }
    }
}

/**
 * Vérifie qu'un appel lève bien l'exception attendue.
 *
 * @param class-string<Throwable> $classe
 * @throws Exception
 */
function leve(string $classe, callable $cas, string $precision = ''): Throwable
{
    try {
        $cas();
    } catch (Throwable $e) {
        if ($e instanceof $classe) {
            return $e;
        }

        throw new Exception(sprintf(
            '%sattendu %s, obtenu %s (%s)',
            $precision === '' ? '' : $precision . ' : ',
            $classe,
            $e::class,
            $e->getMessage()
        ));
    }

    throw new Exception(sprintf(
        '%saucune exception levée, %s attendue',
        $precision === '' ? '' : $precision . ' : ',
        $classe
    ));
}
