<?php

namespace Goldofiles\Files;

/**
 * Vignette prête à être servie.
 */
final class Thumbnail
{
    /**
     * @param string $contents Données binaires de l'image.
     * @param string $mime     Type MIME à annoncer.
     * @param bool   $fromCache Vraie si la vignette venait du cache, pour la
     *                          journalisation et les en-têtes de diagnostic.
     */
    public function __construct(
        public readonly string $contents,
        public readonly string $mime,
        public readonly bool $fromCache = false,
    ) {
    }
}
