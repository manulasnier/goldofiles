<?php

namespace Goldofiles\Storage;

/**
 * Entrée de l'arborescence — un fichier ou un dossier.
 *
 * Objet de transfert immuable produit par les drivers de stockage. Il ne
 * contient que ce que tous les drivers savent fournir : un driver objet (S3)
 * ne connaît ni les permissions POSIX ni les inodes, ils n'ont donc rien à
 * faire ici.
 *
 * `$path` est toujours un chemin *logique* relatif à la racine du stockage,
 * normalisé avec « / » et sans « / » de tête ni de queue. Le chemin physique
 * (ou la clé d'objet) reste l'affaire du driver et ne sort jamais d'ici.
 */
final class Node
{
    /**
     * @param string      $path  Chemin logique relatif à la racine, ex. « photos/2026/vue.jpg »
     * @param string      $name  Nom de l'entrée, ex. « vue.jpg »
     * @param bool        $isDir Vrai s'il s'agit d'un dossier
     * @param int         $size  Taille en octets (0 pour un dossier)
     * @param int         $mtime Date de dernière modification, timestamp UNIX
     * @param string|null $mime  Type MIME réel, null si inconnu ou dossier
     */
    public function __construct(
        public readonly string $path,
        public readonly string $name,
        public readonly bool $isDir,
        public readonly int $size = 0,
        public readonly int $mtime = 0,
        public readonly ?string $mime = null,
    ) {
    }

    /**
     * Extension en minuscules, sans le point. Chaîne vide si absente.
     */
    public function extension(): string
    {
        if ($this->isDir) {
            return '';
        }

        return strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
    }

    /**
     * Chemin logique du dossier parent. Chaîne vide à la racine.
     */
    public function parent(): string
    {
        $position = strrpos($this->path, '/');

        return $position === false ? '' : substr($this->path, 0, $position);
    }
}
