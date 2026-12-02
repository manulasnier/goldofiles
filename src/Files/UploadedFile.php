<?php

namespace Goldofiles\Files;

use Goldofiles\Security\UnsafeFileException;

/**
 * Fichier déposé, extrait d'une entrée de $_FILES.
 *
 * Objet de transfert minimal : il porte ce que PHP a mis à disposition, sans
 * rien interpréter. Toute la validation est du ressort de Security\Validator.
 */
final class UploadedFile
{
    public function __construct(
        public readonly string $clientName,
        public readonly string $path,
        public readonly int $size,
        public readonly int $error = UPLOAD_ERR_OK,
    ) {
    }

    /**
     * Construit l'objet depuis une entrée de $_FILES.
     *
     * `is_uploaded_file()` est vérifié ici, au plus près de la superglobale :
     * c'est le seul endroit où l'on sait que le chemin vient bien de PHP et
     * non d'un paramètre de requête. Sans ce contrôle, un chemin fabriqué
     * transformerait la suite du traitement en lecture de fichier arbitraire.
     *
     * @param array<string, mixed> $entry
     * @throws UnsafeFileException Si l'entrée est malformée ou si le fichier
     *                             temporaire n'est pas issu d'un dépôt HTTP.
     */
    public static function fromArray(array $entry): self
    {
        foreach (['name', 'tmp_name', 'size', 'error'] as $key) {
            if (!array_key_exists($key, $entry)) {
                throw new UnsafeFileException('Entrée de dépôt malformée.');
            }
        }

        // Un dépôt multiple mal formé fait arriver des tableaux ici. On refuse
        // plutôt que de convertir : ce n'est pas la forme attendue.
        if (!is_string($entry['name']) || !is_string($entry['tmp_name'])) {
            throw new UnsafeFileException('Entrée de dépôt malformée.');
        }

        $error = (int) $entry['error'];

        if ($error === UPLOAD_ERR_OK && !is_uploaded_file($entry['tmp_name'])) {
            throw new UnsafeFileException('Fichier temporaire non issu d\'un dépôt HTTP.');
        }

        return new self(
            clientName: $entry['name'],
            path: $entry['tmp_name'],
            size: (int) $entry['size'],
            error: $error,
        );
    }
}
