<?php

namespace Goldofiles\Security;

/**
 * Résultat d'un dépôt validé, prêt à être écrit dans le stockage.
 *
 * `$contents` porte le contenu de remplacement quand la validation a dû
 * réécrire le fichier — c'est le cas d'un SVG assaini. Quand il vaut null,
 * l'écriture se fait par flux depuis `$sourcePath`, sans charger le fichier
 * en mémoire.
 */
final class CheckedUpload
{
    /**
     * @param string      $name      Nom assaini, extension comprise.
     * @param string      $extension Extension en minuscules, sans point.
     * @param string      $sourcePath Chemin du fichier temporaire.
     * @param string|null $contents  Contenu de remplacement, ou null.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $extension,
        public readonly string $sourcePath,
        public readonly ?string $contents = null,
    ) {
    }

    /**
     * Le contenu a-t-il été réécrit par la validation ?
     */
    public function isRewritten(): bool
    {
        return $this->contents !== null;
    }
}
