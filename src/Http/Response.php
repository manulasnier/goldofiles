<?php

namespace Goldofiles\Http;

/**
 * Réponse HTTP.
 *
 * Toutes les réponses JSON partagent la même enveloppe :
 *
 *     { "ok": true,  "data": { … }, "feedback": { "level": …, "message": … } }
 *     { "ok": false,               "feedback": { "level": "error", "message": … } }
 *
 * `feedback` est présent des deux côtés, y compris en cas de succès. L'interface
 * n'a donc qu'un seul chemin d'affichage : elle lit `feedback` et le rend en
 * bandeau, sans avoir à déduire quoi dire d'un code HTTP. C'est aussi ce qui
 * garantit qu'aucune erreur ne peut rester muette côté navigateur.
 */
final class Response
{
    /** Nonce CSP de la requête courante, partagé par toutes les réponses. */
    private static ?string $nonce = null;

    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        private readonly int $status,
        private readonly string $body,
        private readonly array $headers = [],
    ) {
    }

    /**
     * Nonce à porter sur les balises `<style>` et `<script>` en ligne.
     *
     * Permet une politique CSP sans `unsafe-inline` : seuls les blocs portant
     * ce nonce s'exécutent, ce qui neutralise une injection de balise même si
     * un échappement venait à manquer quelque part dans les vues.
     */
    public static function nonce(): string
    {
        return self::$nonce ??= base64_encode(random_bytes(16));
    }

    /**
     * Réponse de succès.
     *
     * @param array<string, mixed> $data
     */
    public static function ok(array $data = [], ?Feedback $feedback = null): self
    {
        return self::json([
            'ok' => true,
            'data' => $data,
            'feedback' => $feedback?->toArray(),
        ], 200);
    }

    /**
     * Réponse d'échec construite depuis une exception HTTP.
     */
    public static function failure(HttpException $exception): self
    {
        return self::json([
            'ok' => false,
            'feedback' => $exception->feedback()->toArray(),
        ], $exception->status());
    }

    /**
     * Page HTML de l'interface.
     *
     * `frame-ancestors 'self'` et non `X-Frame-Options: DENY` : la médiathèque
     * est précisément affichée dans une iframe par CKEditor, sur le même
     * domaine. L'interdire casserait l'usage principal du composant.
     */
    public static function html(string $body): self
    {
        $nonce = self::nonce();

        $csp = implode('; ', [
            "default-src 'none'",
            "img-src 'self' data:",
            "style-src 'self' 'nonce-{$nonce}'",
            "script-src 'self' 'nonce-{$nonce}'",
            "font-src 'self'",
            "connect-src 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "base-uri 'none'",
        ]);

        return new self(200, $body, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => $csp,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Sert un fichier au navigateur.
     *
     * Trois précautions, qui répondent au même problème : un fichier déposé par
     * un utilisateur ne doit jamais pouvoir s'exécuter dans le contexte du site.
     *
     * - `Content-Type` forcé depuis notre propre table, jamais deviné.
     * - `nosniff`, sans quoi un navigateur peut requalifier le contenu et
     *   ignorer le type annoncé.
     * - `sandbox` en CSP, qui neutralise l'exécution de script même pour un SVG
     *   déposé avant l'installation du composant, donc jamais assaini.
     *
     * @param bool $inline Affichage direct plutôt que téléchargement.
     */
    public static function file(
        string $contents,
        string $mime,
        string $filename,
        bool $inline = false,
        int $maxAge = 0,
    ): self {
        return new self(200, $contents, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($contents),
            'Content-Disposition' => sprintf(
                '%s; filename="%s"; filename*=UTF-8\'\'%s',
                $inline ? 'inline' : 'attachment',
                addcslashes(self::asciiFilename($filename), '"\\'),
                rawurlencode($filename)
            ),
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $maxAge > 0 ? "private, max-age={$maxAge}" : 'no-store',
        ]);
    }

    /**
     * Réponse JSON brute.
     *
     * @param array<string, mixed> $payload
     */
    public static function json(array $payload, int $status = 200): self
    {
        $encoded = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        return new self($status, $encoded, [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Encode une valeur pour insertion dans un `<script>` d'une page HTML.
     *
     * Les drapeaux HEX_* sont indispensables : sans eux, une chaîne contenant
     * `</script>` ferme la balise et tout ce qui suit devient du HTML exécuté.
     * C'est exactement le correctif qui avait dû être appliqué à la main sur
     * `tpl/tpl_javascript.php` dans KCFinder.
     */
    public static function jsonForHtml(mixed $value): string
    {
        return (string) json_encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Émet la réponse.
     */
    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);

            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        echo $this->body;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Repli ASCII d'un nom de fichier pour l'en-tête `Content-Disposition`.
     *
     * L'en-tête accepte deux formes : `filename` en ASCII, historique et
     * comprise partout, et `filename*` en UTF-8 percent-encodé. On envoie les
     * deux, les navigateurs récents retenant la seconde.
     */
    private static function asciiFilename(string $filename): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '_', $filename);

        return $ascii === '' ? 'fichier' : $ascii;
    }
}
