<?php

namespace Goldofiles\Files;

use Transliterator;

/**
 * Normalisation et assainissement des chemins et des noms.
 *
 * Point de passage obligatoire entre l'entrée navigateur et la couche de
 * stockage : aucun chemin issu d'une requête ne doit atteindre un driver sans
 * être passé par path() ou segment().
 *
 * Les deux méthodes ne jouent pas le même rôle et n'ont volontairement pas la
 * même sévérité :
 *
 * - path() valide un chemin de *navigation* vers une arborescence qui existe
 *   déjà. Elle contrôle la dangerosité (remontée, octet nul, caractère de
 *   contrôle) mais laisse passer accents et majuscules : un projet qui migre
 *   depuis KCFinder arrive avec des dossiers nommés « Photos/Été 2025 », et
 *   les refuser rendrait la médiathèque existante inaccessible.
 *
 * - segment() normalise un nom au moment où on le *crée* (dépôt d'un fichier,
 *   nouveau dossier, renommage). C'est là qu'on impose la forme canonique,
 *   sans casser l'existant.
 */
final class PathResolver
{
    /** Longueur maximale d'un nom de fichier ou de dossier, extension comprise. */
    private const MAX_SEGMENT_LENGTH = 120;

    /** Profondeur maximale d'arborescence, garde-fou contre les chemins absurdes. */
    private const MAX_DEPTH = 16;

    /**
     * Noms réservés sous Windows, qui restent réservés même suffixés d'une
     * extension. Un projet déployé sous Linux peut malgré tout être développé
     * ou sauvegardé sous Windows.
     */
    private const RESERVED_NAMES = [
        'con', 'prn', 'aux', 'nul',
        'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8', 'com9',
        'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9',
    ];

    /**
     * Valide un chemin logique de navigation venu de la requête.
     *
     * @param string $raw Chemin brut, ex. « photos/2026 » ou « /Photos/Été 2025/ »
     * @return string Chemin validé sans « / » de tête ni de queue, ou chaîne
     *                vide pour la racine.
     * @throws InvalidPathException Si le chemin contient un segment dangereux.
     */
    public static function path(string $raw): string
    {
        if (str_contains($raw, "\0")) {
            throw new InvalidPathException('Octet nul dans le chemin.');
        }

        $raw = trim(str_replace('\\', '/', $raw), '/');

        if ($raw === '') {
            return '';
        }

        $segments = [];

        foreach (explode('/', $raw) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new InvalidPathException('Remontée de dossier refusée.');
            }

            self::assertNavigable($segment);

            $segments[] = $segment;
        }

        if (count($segments) > self::MAX_DEPTH) {
            throw new InvalidPathException('Profondeur de chemin excessive.');
        }

        return implode('/', $segments);
    }

    /**
     * Vérifie qu'un segment issu de la requête peut désigner une entrée
     * existante sans danger.
     *
     * On ne juge pas ici de la forme du nom, seulement de sa nocivité : ce qui
     * est refusé, c'est ce qui permettrait de sortir de l'arborescence ou de
     * fabriquer un chemin que le système de fichiers interpréterait autrement
     * que ce qui est affiché.
     *
     * @throws InvalidPathException
     */
    private static function assertNavigable(string $segment): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
            throw new InvalidPathException('Caractère de contrôle dans le chemin.');
        }

        if (strlen($segment) > self::MAX_SEGMENT_LENGTH) {
            throw new InvalidPathException('Segment de chemin trop long.');
        }

        // Un segment fait uniquement de points (« .. » est déjà écarté plus
        // haut, mais « ... » et au-delà restent des chemins pièges) n'a aucun
        // usage légitime et embrouille les comparaisons de préfixe.
        if (trim($segment, '.') === '') {
            throw new InvalidPathException('Segment de chemin invalide.');
        }
    }

    /**
     * Assainit un nom de fichier ou de dossier au moment de sa création.
     *
     * Le point important est la réduction à *un seul* point : « note.php.jpg »
     * devient « note-php.jpg ». Les extensions multiples sont le vecteur
     * classique d'exécution derrière un `AddHandler` mal configuré, et on ne
     * peut pas s'appuyer sur un `.htaccess` pour s'en protéger — certains
     * hébergements imposent `AllowOverride None`.
     *
     * @return string Nom assaini, jamais vide (« sans-nom » en dernier recours).
     */
    public static function segment(string $raw): string
    {
        $raw = str_replace("\0", '', $raw);

        // Sémantique de basename : un nom déposé par un navigateur peut arriver
        // sous la forme « ../../etc/passwd » ou « C:\tmp\photo.jpg ». Seule la
        // dernière portion est un nom de fichier, le reste est du bruit qu'on
        // ne cherche pas à conserver.
        $raw = (string) preg_replace('#^.*[/\\\\]#', '', $raw);
        $raw = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $raw);

        // Les points de tête sont retirés avant l'analyse de l'extension, sans
        // quoi « .htaccess » serait lu comme un fichier sans nom d'extension
        // « htaccess » — un résultat correct mais illisible.
        $raw = ltrim(trim($raw), '.');

        $extension = strtolower(pathinfo($raw, PATHINFO_EXTENSION));
        $base = $extension === '' ? $raw : substr($raw, 0, -(strlen($extension) + 1));

        $base = self::slug($base);
        $extension = (string) preg_replace('/[^a-z0-9]/', '', $extension);

        if ($base === '' || in_array($base, self::RESERVED_NAMES, true)) {
            $base = $base === '' ? 'sans-nom' : 'fichier-' . $base;
        }

        $limit = self::MAX_SEGMENT_LENGTH - ($extension === '' ? 0 : strlen($extension) + 1);
        $base = rtrim(substr($base, 0, max(1, $limit)), '-.');

        if ($base === '') {
            $base = 'sans-nom';
        }

        return $extension === '' ? $base : $base . '.' . $extension;
    }

    /**
     * Réduit une chaîne à un identifiant sûr pour une URL et un système de
     * fichiers : minuscules, sans accent, sans espace, sans point.
     */
    private static function slug(string $value): string
    {
        $value = mb_strtolower(self::deaccent($value), 'UTF-8');
        $value = str_replace('.', '-', $value);
        $value = (string) preg_replace('/[^a-z0-9_-]+/', '-', $value);
        $value = (string) preg_replace('/-{2,}/', '-', $value);

        return trim($value, '-_');
    }

    /**
     * Remplace les caractères accentués par leur équivalent ASCII.
     *
     * `iconv('ASCII//TRANSLIT')` est écarté volontairement : son résultat
     * dépend de l'implémentation libc. Sous macOS (BSD) « Été » ressort en
     * « 'Et'e », l'accent devenant un caractère ASCII à part entière, là où la
     * glibc rend « Ete ». Un composant qui doit produire le même nom de fichier
     * en dev et en prod ne peut pas s'appuyer là-dessus.
     *
     * L'extension intl est utilisée quand elle est présente — elle couvre bien
     * plus large que la table — sinon on retombe sur la table, qui traite les
     * cas français et européens courants.
     */
    private static function deaccent(string $value): string
    {
        static $transliterator = null;

        if ($transliterator === null && class_exists(Transliterator::class)) {
            $transliterator = Transliterator::create('Any-Latin; Latin-ASCII') ?? false;
        }

        if ($transliterator instanceof Transliterator) {
            $converted = $transliterator->transliterate($value);

            if ($converted !== false) {
                return $converted;
            }
        }

        $table = [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
            'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
            'æ' => 'ae', 'œ' => 'oe', 'ß' => 'ss', 'ø' => 'o', 'å' => 'a',
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A',
            'Ç' => 'C', 'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O',
            'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y',
            'Æ' => 'AE', 'Œ' => 'OE', 'Ø' => 'O',
        ];

        return strtr($value, $table);
    }

    /**
     * Concatène un dossier et un segment en chemin logique.
     */
    public static function join(string $dir, string $segment): string
    {
        return $dir === '' ? $segment : $dir . '/' . $segment;
    }
}
