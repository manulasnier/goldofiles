<?php

namespace Goldofiles\Integration;

use Goldofiles\Http\Request;
use Goldofiles\Http\Response;

/**
 * Intégration avec CKEditor 4.
 *
 * CKEditor 4 n'a pas besoin de plugin : il ouvre l'URL déclarée dans
 * `filebrowserBrowseUrl` et attend qu'on rappelle une fonction dont il a passé
 * le numéro en paramètre. Le protocole tient en deux appels, et c'est
 * précisément pour cela qu'il faut le traiter avec méfiance : tout arrive par
 * la barre d'adresse.
 *
 * Deux valeurs viennent de la requête et finissent dans une page HTML :
 *
 * - `CKEditorFuncNum`, injecté dans un `<script>`. Il est converti en entier,
 *   ce qui le rend inoffensif par construction plutôt que par échappement.
 *   C'est le correctif qui avait dû être appliqué à la main sur
 *   `core/class/uploader.php` dans KCFinder.
 * - `opener`, qui décide du mode de retour. Il est validé contre une liste
 *   blanche : une valeur inconnue retombe sur le mode autonome, jamais sur un
 *   comportement deviné.
 */
final class CKEditor
{
    /** Modes d'ouverture reconnus. */
    private const OPENERS = ['ckeditor', 'standalone'];

    /**
     * Numéro de fonction de rappel, forcé en entier.
     */
    public static function funcNum(Request $request): int
    {
        return $request->int('CKEditorFuncNum');
    }

    /**
     * Mode d'ouverture, validé contre la liste blanche.
     */
    public static function opener(Request $request): string
    {
        $opener = strtolower($request->string('opener'));

        if (in_array($opener, self::OPENERS, true)) {
            return $opener;
        }

        // CKEditor ne passe pas toujours « opener » mais passe toujours
        // CKEditorFuncNum : sa présence suffit à identifier l'appelant.
        return $request->has('CKEditorFuncNum') ? 'ckeditor' : 'standalone';
    }

    /**
     * CKEditor attend-il une réponse JSON plutôt que la page de rappel ?
     *
     * Il ajoute `responseType=json` quand le projet a réglé
     * `filebrowserUploadMethod = 'xhr'`, qui est le mode recommandé depuis
     * CKEditor 4.5 — le dépôt se fait alors sans iframe cachée.
     */
    public static function wantsJson(Request $request): bool
    {
        return $request->string('responseType') === 'json';
    }

    /**
     * Réponse de dépôt réussi.
     */
    public static function uploaded(Request $request, string $url, string $fileName): Response
    {
        if (self::wantsJson($request)) {
            return Response::json([
                'uploaded' => 1,
                'fileName' => $fileName,
                'url' => $url,
            ]);
        }

        return self::callback(self::funcNum($request), $url, '');
    }

    /**
     * Réponse de dépôt refusé.
     *
     * Le message est celui destiné à l'utilisateur : CKEditor l'affiche tel
     * quel dans sa propre boîte de dialogue.
     */
    public static function rejected(Request $request, string $message): Response
    {
        if (self::wantsJson($request)) {
            return Response::json([
                'uploaded' => 0,
                'error' => ['message' => $message],
            ]);
        }

        return self::callback(self::funcNum($request), '', $message);
    }

    /**
     * Page de rappel du protocole historique.
     *
     * Les trois valeurs injectées passent par `jsonForHtml()`, dont les
     * drapeaux `JSON_HEX_*` empêchent qu'une chaîne contenant `</script>` ne
     * ferme la balise et transforme la suite en HTML exécuté.
     */
    private static function callback(int $funcNum, string $url, string $message): Response
    {
        $nonce = Response::nonce();

        $script = sprintf(
            'window.parent.CKEDITOR.tools.callFunction(%d, %s, %s);',
            $funcNum,
            Response::jsonForHtml($url),
            Response::jsonForHtml($message)
        );

        return Response::html(
            '<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>Dépôt</title></head>'
            . '<body><script nonce="' . htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') . '">'
            . $script
            . '</script></body></html>'
        );
    }
}
