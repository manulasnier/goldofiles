<?php

namespace Goldofiles\Storage;

use Goldofiles\Files\MimeMap;

/**
 * Driver de stockage sur système de fichiers.
 *
 * Toute la traduction « chemin logique → chemin physique » est concentrée dans
 * physical(). C'est le seul endroit du driver qui construit un chemin réel, et
 * il refuse systématiquement ce qui sortirait de la racine — y compris par un
 * lien symbolique, que realpath() résout avant comparaison.
 *
 * Les liens symboliques rencontrés dans un listing sont ignorés : ils n'ont
 * aucun usage légitime dans une médiathèque et sont le moyen le plus simple de
 * faire fuiter un fichier situé hors de la racine.
 */
final class LocalStorage implements StorageInterface
{
    /** Racine physique absolue, sans « / » final. */
    private readonly string $root;

    /** Préfixe d'URL publique, sans « / » final. */
    private readonly string $baseUrl;

    /**
     * @param string $root    Chemin physique absolu de la racine des médias.
     * @param string $baseUrl URL publique correspondant à cette racine.
     * @param int    $dirPerms  Permissions des dossiers créés.
     * @param int    $filePerms Permissions des fichiers créés.
     *
     * @throws StorageException Si la racine n'existe pas ou n'est pas un dossier.
     */
    public function __construct(
        string $root,
        string $baseUrl,
        private readonly int $dirPerms = 0755,
        private readonly int $filePerms = 0644,
    ) {
        $resolved = realpath($root);

        if ($resolved === false || !is_dir($resolved)) {
            throw new StorageException("Racine de stockage introuvable : {$root}");
        }

        if (!is_writable($resolved)) {
            throw new StorageException("Racine de stockage non accessible en écriture : {$resolved}");
        }

        $this->root = rtrim(str_replace('\\', '/', $resolved), '/');
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function exists(string $path): bool
    {
        return file_exists($this->physical($path));
    }

    public function isDir(string $path): bool
    {
        return is_dir($this->physical($path));
    }

    public function list(string $dir): array
    {
        $physical = $this->physical($dir);

        if (!is_dir($physical)) {
            throw new StorageException("Dossier introuvable : {$physical}");
        }

        $entries = @scandir($physical);

        if ($entries === false) {
            throw new StorageException("Dossier illisible : {$physical}");
        }

        $prefix = $dir === '' ? '' : $dir . '/';
        $nodes = [];

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $target = $physical . '/' . $name;

            if (is_link($target)) {
                continue;
            }

            $nodes[] = $this->buildNode($prefix . $name, $name, $target);
        }

        return $nodes;
    }

    public function node(string $path): Node
    {
        $physical = $this->physical($path);

        if (!file_exists($physical)) {
            throw new StorageException("Entrée introuvable : {$physical}");
        }

        $name = $path === '' ? '' : basename($path);

        return $this->buildNode($path, $name, $physical);
    }

    public function read(string $path): string
    {
        $contents = @file_get_contents($this->physical($path));

        if ($contents === false) {
            throw new StorageException("Lecture impossible : {$path}");
        }

        return $contents;
    }

    public function readStream(string $path)
    {
        $stream = @fopen($this->physical($path), 'rb');

        if ($stream === false) {
            throw new StorageException("Ouverture impossible : {$path}");
        }

        return $stream;
    }

    public function write(string $path, string $contents): void
    {
        $physical = $this->physical($path);
        $this->ensureParent($physical);

        if (@file_put_contents($physical, $contents, LOCK_EX) === false) {
            throw new StorageException("Écriture impossible : {$physical}");
        }

        @chmod($physical, $this->filePerms);
    }

    public function writeStream(string $path, $stream): void
    {
        $physical = $this->physical($path);
        $this->ensureParent($physical);

        // Écriture dans un fichier temporaire du même dossier puis rename() :
        // le fichier n'apparaît sous son nom définitif qu'une fois complet, ce
        // qui évite qu'une requête concurrente lise un média tronqué.
        $temporary = $physical . '.' . bin2hex(random_bytes(6)) . '.part';
        $handle = @fopen($temporary, 'wb');

        if ($handle === false) {
            throw new StorageException("Écriture impossible : {$temporary}");
        }

        $copied = @stream_copy_to_stream($stream, $handle);
        fclose($handle);

        if ($copied === false) {
            @unlink($temporary);

            throw new StorageException("Copie du flux interrompue : {$physical}");
        }

        if (!@rename($temporary, $physical)) {
            @unlink($temporary);

            throw new StorageException("Renommage impossible : {$physical}");
        }

        @chmod($physical, $this->filePerms);
    }

    public function delete(string $path): void
    {
        $physical = $this->physical($path);

        if (!file_exists($physical)) {
            return;
        }

        if (is_dir($physical)) {
            throw new StorageException("delete() attend un fichier : {$physical}");
        }

        if (!@unlink($physical)) {
            throw new StorageException("Suppression impossible : {$physical}");
        }
    }

    public function createDir(string $path): void
    {
        $physical = $this->physical($path);

        if (is_dir($physical)) {
            return;
        }

        if (!@mkdir($physical, $this->dirPerms, true) && !is_dir($physical)) {
            throw new StorageException("Création de dossier impossible : {$physical}");
        }
    }

    public function deleteDir(string $path): void
    {
        if ($path === '') {
            throw new StorageException('Suppression de la racine refusée.');
        }

        $physical = $this->physical($path);

        if (!is_dir($physical)) {
            return;
        }

        $this->purge($physical);

        if (!@rmdir($physical)) {
            throw new StorageException("Suppression de dossier impossible : {$physical}");
        }
    }

    public function move(string $from, string $to): void
    {
        $source = $this->physical($from);
        $destination = $this->physical($to);

        if (!file_exists($source)) {
            throw new StorageException("Source introuvable : {$source}");
        }

        if (file_exists($destination)) {
            throw new StorageException("Destination déjà occupée : {$destination}");
        }

        $this->ensureParent($destination);

        if (!@rename($source, $destination)) {
            throw new StorageException("Déplacement impossible : {$source}");
        }
    }

    public function copy(string $from, string $to): void
    {
        $source = $this->physical($from);
        $destination = $this->physical($to);

        if (!file_exists($source)) {
            throw new StorageException("Source introuvable : {$source}");
        }

        if (file_exists($destination)) {
            throw new StorageException("Destination déjà occupée : {$destination}");
        }

        $this->ensureParent($destination);

        if (is_dir($source)) {
            $this->copyDir($source, $destination);

            return;
        }

        if (!@copy($source, $destination)) {
            throw new StorageException("Copie impossible : {$source}");
        }

        @chmod($destination, $this->filePerms);
    }

    public function url(string $path): string
    {
        $segments = array_map(rawurlencode(...), explode('/', $path));

        return $this->baseUrl . '/' . implode('/', $segments);
    }

    /**
     * Traduit un chemin logique en chemin physique et vérifie le confinement.
     *
     * Le contrôle est fait en deux temps parce qu'aucun des deux ne suffit :
     * la comparaison lexicale couvre les chemins qui n'existent pas encore
     * (création, upload, destination d'un déplacement), et realpath() couvre
     * les liens symboliques, invisibles à l'analyse lexicale.
     *
     * @throws StorageException Si le chemin sort de la racine.
     */
    private function physical(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        $candidate = $path === '' ? $this->root : $this->root . '/' . $path;

        if (!$this->isInside($this->lexicalNormalize($candidate))) {
            throw new StorageException("Chemin hors racine : {$candidate}");
        }

        $resolved = realpath($candidate);

        if ($resolved !== false && !$this->isInside(str_replace('\\', '/', $resolved))) {
            throw new StorageException("Chemin hors racine après résolution : {$candidate}");
        }

        return $candidate;
    }

    /**
     * Le chemin est-il la racine elle-même ou situé dessous ?
     */
    private function isInside(string $absolute): bool
    {
        return $absolute === $this->root || str_starts_with($absolute, $this->root . '/');
    }

    /**
     * Résout « . » et « .. » sans toucher au disque.
     *
     * realpath() ne peut pas faire ce travail ici : il renvoie false dès que
     * le chemin n'existe pas encore, or on doit valider les destinations avant
     * de les créer.
     */
    private function lexicalNormalize(string $absolute): string
    {
        $segments = [];

        foreach (explode('/', $absolute) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return '/' . implode('/', $segments);
    }

    /**
     * Construit un Node à partir d'un chemin physique existant.
     */
    private function buildNode(string $logical, string $name, string $physical): Node
    {
        $isDir = is_dir($physical);

        return new Node(
            path: $logical,
            name: $name,
            isDir: $isDir,
            size: $isDir ? 0 : (int) @filesize($physical),
            mtime: (int) @filemtime($physical),
            mime: $isDir ? null : (MimeMap::detect($physical) ?: null),
        );
    }

    /**
     * Crée le dossier parent d'un chemin physique s'il manque.
     */
    private function ensureParent(string $physical): void
    {
        $parent = dirname($physical);

        if (!is_dir($parent) && !@mkdir($parent, $this->dirPerms, true) && !is_dir($parent)) {
            throw new StorageException("Création de dossier impossible : {$parent}");
        }
    }

    /**
     * Vide un dossier de son contenu, récursivement, sans le supprimer.
     */
    private function purge(string $physical): void
    {
        $entries = @scandir($physical);

        if ($entries === false) {
            throw new StorageException("Dossier illisible : {$physical}");
        }

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $target = $physical . '/' . $name;

            if (is_dir($target) && !is_link($target)) {
                $this->purge($target);

                if (!@rmdir($target)) {
                    throw new StorageException("Suppression de dossier impossible : {$target}");
                }

                continue;
            }

            if (!@unlink($target)) {
                throw new StorageException("Suppression impossible : {$target}");
            }
        }
    }

    /**
     * Copie récursive d'un dossier physique vers une destination inexistante.
     */
    private function copyDir(string $source, string $destination): void
    {
        if (!@mkdir($destination, $this->dirPerms, true) && !is_dir($destination)) {
            throw new StorageException("Création de dossier impossible : {$destination}");
        }

        $entries = @scandir($source);

        if ($entries === false) {
            throw new StorageException("Dossier illisible : {$source}");
        }

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $from = $source . '/' . $name;
            $to = $destination . '/' . $name;

            if (is_link($from)) {
                continue;
            }

            if (is_dir($from)) {
                $this->copyDir($from, $to);

                continue;
            }

            if (!@copy($from, $to)) {
                throw new StorageException("Copie impossible : {$from}");
            }

            @chmod($to, $this->filePerms);
        }
    }
}
