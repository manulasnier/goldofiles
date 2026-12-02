<?php

namespace Goldofiles\Storage;

/**
 * Contrat de la couche de stockage.
 *
 * Toutes les méthodes reçoivent des chemins *logiques* relatifs à la racine,
 * déjà normalisés et confinés par Goldofiles\Files\PathResolver. Un driver n'a
 * donc pas à se défendre contre « ../ » — mais il reste responsable de ne
 * jamais sortir de sa propre racine, en défense secondaire.
 *
 * L'interface est volontairement réduite au strict nécessaire : elle doit
 * pouvoir être implémentée par un stockage objet (S3) aussi bien que par un
 * système de fichiers. C'est pour cette raison qu'on n'y trouve ni notion de
 * permissions POSIX, ni `realpath`, ni parcours récursif implicite.
 *
 * @see LocalStorage Implémentation système de fichiers, seule fournie à ce jour.
 */
interface StorageInterface
{
    /**
     * L'entrée existe-t-elle, fichier ou dossier ?
     */
    public function exists(string $path): bool;

    /**
     * L'entrée est-elle un dossier ?
     *
     * Retourne false si l'entrée n'existe pas.
     */
    public function isDir(string $path): bool;

    /**
     * Contenu direct d'un dossier, sans récursion.
     *
     * @return list<Node> Dossiers et fichiers mélangés, ordre non garanti :
     *                    le tri est de la responsabilité de l'appelant.
     * @throws StorageException Si le dossier n'existe pas ou n'est pas lisible.
     */
    public function list(string $dir): array;

    /**
     * Métadonnées d'une entrée.
     *
     * @throws StorageException Si l'entrée n'existe pas.
     */
    public function node(string $path): Node;

    /**
     * Contenu binaire complet d'un fichier.
     *
     * À réserver aux petits fichiers (vignettes, sondage d'en-tête).
     * Pour servir un fichier au navigateur, utiliser readStream().
     *
     * @throws StorageException
     */
    public function read(string $path): string;

    /**
     * Flux de lecture d'un fichier, à charge de l'appelant de le refermer.
     *
     * @return resource
     * @throws StorageException
     */
    public function readStream(string $path);

    /**
     * Écrit un fichier, en écrasant s'il existe déjà.
     *
     * @throws StorageException
     */
    public function write(string $path, string $contents): void;

    /**
     * Écrit un fichier depuis un flux, en écrasant s'il existe déjà.
     *
     * C'est la voie normale pour un upload : elle évite de charger le fichier
     * entier en mémoire.
     *
     * @param resource $stream
     * @throws StorageException
     */
    public function writeStream(string $path, $stream): void;

    /**
     * Supprime un fichier. Ne fait rien s'il n'existe pas.
     *
     * @throws StorageException
     */
    public function delete(string $path): void;

    /**
     * Crée un dossier, y compris ses parents manquants.
     *
     * Ne fait rien s'il existe déjà.
     *
     * @throws StorageException
     */
    public function createDir(string $path): void;

    /**
     * Supprime un dossier et tout son contenu, récursivement.
     *
     * @throws StorageException
     */
    public function deleteDir(string $path): void;

    /**
     * Déplace ou renomme une entrée, fichier ou dossier.
     *
     * @throws StorageException Si la destination existe déjà.
     */
    public function move(string $from, string $to): void;

    /**
     * Copie une entrée, fichier ou dossier.
     *
     * @throws StorageException Si la destination existe déjà.
     */
    public function copy(string $from, string $to): void;

    /**
     * URL publique d'un fichier, telle qu'insérée dans le contenu CKEditor.
     *
     * Un driver dont les objets ne sont pas publics (S3 privé) renvoie ici une
     * URL applicative signée et expirante, pas l'emplacement réel de l'objet.
     */
    public function url(string $path): string;
}
