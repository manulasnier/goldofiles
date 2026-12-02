<?php

/**
 * Interface de la médiathèque.
 *
 * C'est l'URL à déclarer dans `filebrowserBrowseUrl` et
 * `filebrowserImageBrowseUrl` de CKEditor.
 *
 * Ce fichier ne contient volontairement aucune logique : tout passe par App,
 * qui applique les gardes dans l'ordre. Un point d'entrée qui déciderait
 * quelque chose par lui-même serait un endroit de plus où un contrôle peut
 * manquer.
 */

require __DIR__ . '/src/Autoload.php';

use Goldofiles\App;
use Goldofiles\Http\Request;
use Goldofiles\Http\Response;
use Goldofiles\Integration\CKEditor;
use Goldofiles\Version;

$request = Request::fromGlobals();

try {
    $app = App::fromConfigFile(__DIR__ . '/config.php');
    $app->authorize();
} catch (Throwable $exception) {
    // Avant d'avoir une application, on n'a ni journal ni traduction
    // d'exception : la réponse reste minimale et ne révèle rien.
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    error_log('[goldofiles] démarrage : ' . $exception->getMessage());

    exit('<!doctype html><html lang="fr"><meta charset="utf-8"><title>Accès refusé</title>'
        . '<p style="font:14px system-ui;padding:24px">La médiathèque n\'est pas accessible.</p>');
}

$type = $request->type();

if (!$app->config()->hasType($type)) {
    $type = 'files';
}

$amorce = [
    'api' => 'api.php',
    'csrf' => $app->csrf()->token(),
    'chemin' => $request->path(),
    'type' => $type,
    'opener' => CKEditor::opener($request),
    'funcNum' => CKEditor::funcNum($request),
    'titre' => (string) $app->config()->get('ui.title', 'Médiathèque'),
    'permissions' => $app->config()->get('permissions'),
    'version' => Version::NUMBER,
    'majPossible' => $app->updateAvailable(),
];

$titre = $amorce['titre'];
$nonce = Response::nonce();
$assets = 'dist/';

ob_start();
require __DIR__ . '/views/app.php';

Response::html((string) ob_get_clean())->send();
