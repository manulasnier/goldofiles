<?php

/**
 * Point d'entrée de l'API JSON.
 *
 * Sert le listing, les vignettes, les téléchargements et toutes les opérations
 * de modification. Ce fichier ne fait que passer la requête à App : les gardes
 * — authentification, méthode, CSRF, permission — y sont appliquées dans
 * l'ordre, une fois pour toutes.
 */

require __DIR__ . '/src/Autoload.php';

use Goldofiles\App;
use Goldofiles\Http\Request;
use Goldofiles\Http\Response;

try {
    $app = App::fromConfigFile(__DIR__ . '/config.php');
} catch (Throwable $exception) {
    error_log('[goldofiles] démarrage : ' . $exception->getMessage());

    Response::json([
        'ok' => false,
        'feedback' => [
            'level' => 'error',
            'message' => 'La médiathèque est mal configurée. Prévenez votre prestataire.',
        ],
    ], 500)->send();

    exit;
}

$app->handle(Request::fromGlobals())->send();
