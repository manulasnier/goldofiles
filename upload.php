<?php

/**
 * Dépôt rapide depuis CKEditor.
 *
 * C'est l'URL à déclarer dans `filebrowserUploadUrl` et
 * `filebrowserImageUploadUrl`. Elle répond dans le format attendu par
 * CKEditor, pas dans l'enveloppe JSON du reste de l'API : c'est l'éditeur qui
 * lit cette réponse, pas notre interface.
 *
 * Le jeton CSRF est exigé ici comme partout ailleurs. CKEditor ne le transmet
 * pas de lui-même : le projet doit le lui donner, voir la section
 * « Branchement CKEditor » du README. Sans cette exigence, l'URL de dépôt
 * serait un formulaire ouvert à toute page tierce visitée par une personne
 * connectée au back-office.
 */

require __DIR__ . '/src/Autoload.php';

use Goldofiles\App;
use Goldofiles\Http\HttpException;
use Goldofiles\Http\Request;
use Goldofiles\Integration\CKEditor;

$request = Request::fromGlobals();

try {
    $app = App::fromConfigFile(__DIR__ . '/config.php');
} catch (Throwable $exception) {
    error_log('[goldofiles] démarrage : ' . $exception->getMessage());

    CKEditor::rejected($request, 'La médiathèque est mal configurée.')->send();

    exit;
}

try {
    $app->authorize();

    if (!$request->isPost()) {
        throw HttpException::badRequest('Méthode non autorisée.');
    }

    $app->csrf()->check($request);

    // CKEditor nomme son champ « upload ». On accepte aussi « files » pour que
    // la même URL puisse servir à un formulaire maison.
    $uploads = $request->uploadedFiles('upload');

    if ($uploads === []) {
        $uploads = $request->uploadedFiles('files');
    }

    if ($uploads === []) {
        throw HttpException::badRequest('Aucun fichier reçu.');
    }

    $type = $request->type();

    if (!$app->config()->hasType($type)) {
        throw HttpException::badRequest('Type de fichier non pris en charge.');
    }

    $node = $app->files()->upload($uploads[0], $request->path(), $type);
    $presented = $app->presenter()->one($node);

    CKEditor::uploaded($request, (string) $presented['url'], $node->name)->send();
} catch (Throwable $exception) {
    $http = $app->errors()->toHttpException($exception);

    CKEditor::rejected($request, $http->feedback()->message)->send();
}
