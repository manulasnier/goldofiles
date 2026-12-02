<?php

namespace Goldofiles\Http;

use Goldofiles\Files\PathResolver;
use Goldofiles\Files\InvalidPathException;
use Goldofiles\Files\UploadedFile;
use Goldofiles\Security\UnsafeFileException;

/**
 * Requête HTTP entrante.
 *
 * Enveloppe les superglobales pour que le reste du composant n'y touche jamais
 * directement. Deux bénéfices concrets : les contrôleurs deviennent testables
 * sans simuler un environnement web, et il existe **un seul** endroit où une
 * entrée navigateur devient une valeur typée — donc un seul endroit à relire
 * pour vérifier qu'aucune n'entre sans contrôle.
 */
final class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $files
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly string $method,
        private readonly array $query = [],
        private readonly array $body = [],
        private readonly array $files = [],
        private readonly array $headers = [],
    ) {
    }

    /**
     * Construit la requête depuis les superglobales.
     */
    public static function fromGlobals(): self
    {
        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            query: $_GET,
            body: $_POST,
            files: $_FILES,
            headers: self::readHeaders(),
        );
    }

    public function method(): string
    {
        return $this->method;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    /**
     * Valeur de chaîne, cherchée dans le corps puis dans la requête.
     *
     * Les entrées non scalaires renvoient la valeur par défaut : un paramètre
     * transmis sous forme de tableau (`?path[]=a`) là où une chaîne est
     * attendue est une tentative de faire dérailler le typage, pas une saisie.
     */
    public function string(string $key, string $default = ''): string
    {
        $value = $this->body[$key] ?? $this->query[$key] ?? null;

        return is_scalar($value) ? (string) $value : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->body[$key] ?? $this->query[$key] ?? null;

        return is_numeric($value) ? (int) $value : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->body) || array_key_exists($key, $this->query);
    }

    /**
     * Chemin logique validé, lu depuis le paramètre indiqué.
     *
     * @throws HttpException Si le chemin est refusé par PathResolver.
     */
    public function path(string $key = 'path'): string
    {
        try {
            return PathResolver::path($this->string($key));
        } catch (InvalidPathException $e) {
            throw HttpException::badRequest(
                'Chemin invalide.',
                'Chemin refusé (' . $key . ') : ' . $e->getMessage()
            );
        }
    }

    /**
     * Nom d'action demandée.
     */
    public function action(): string
    {
        return $this->string('action');
    }

    /**
     * Type d'ouverture demandé — le paramètre `type` des URL CKEditor.
     *
     * Repli sur « files » plutôt que sur une chaîne vide : un type absent doit
     * désigner le jeu d'extensions le plus courant, pas un type inconnu qui
     * ferait échouer la requête sans raison lisible.
     */
    public function type(): string
    {
        $type = $this->string('type', 'files');

        return $type === '' ? 'files' : $type;
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * Fichiers déposés sous une clé donnée, normalisés en liste.
     *
     * Gère les deux formes que PHP produit : un fichier unique et la forme
     * « tableau de colonnes » d'un champ `name="fichiers[]"`, dont la structure
     * est transposée par rapport à ce qu'on attend intuitivement.
     *
     * @return list<UploadedFile>
     * @throws UnsafeFileException Si une entrée est malformée ou si le fichier
     *                             temporaire n'est pas issu d'un dépôt HTTP.
     */
    public function uploadedFiles(string $key): array
    {
        $entry = $this->files[$key] ?? null;

        if (!is_array($entry) || !isset($entry['name'])) {
            return [];
        }

        if (!is_array($entry['name'])) {
            return [UploadedFile::fromArray($entry)];
        }

        $files = [];

        foreach (array_keys($entry['name']) as $index) {
            $files[] = UploadedFile::fromArray([
                'name' => $entry['name'][$index] ?? '',
                'tmp_name' => $entry['tmp_name'][$index] ?? '',
                'size' => $entry['size'][$index] ?? 0,
                'error' => $entry['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            ]);
        }

        return $files;
    }

    /**
     * En-têtes de la requête, en minuscules.
     *
     * `getallheaders()` n'existe pas sous tous les SAPI — notamment en CGI —
     * d'où la reconstruction depuis $_SERVER en repli.
     *
     * @return array<string, string>
     */
    private static function readHeaders(): array
    {
        $headers = [];

        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                $headers[strtolower((string) $name)] = (string) $value;
            }

            return $headers;
        }

        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr((string) $key, 5)));
                $headers[$name] = (string) $value;
            }
        }

        return $headers;
    }
}
