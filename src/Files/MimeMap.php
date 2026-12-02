<?php

namespace Goldofiles\Files;

/**
 * Correspondance entre extension et type MIME réel.
 *
 * Sert à détecter le décalage entre ce qu'un fichier prétend être (son
 * extension) et ce qu'il est (son contenu, lu par finfo). Un `.jpg` dont le
 * contenu est du HTML est refusé.
 *
 * Deux réalités de terrain sont assumées ici plutôt que niées :
 *
 * 1. libmagic n'est pas fiable de façon uniforme. Selon l'âge de la base
 *    magic du serveur, un AVIF, un M4A ou un DOCX ressortent en
 *    `application/octet-stream`. Refuser sur cette base produirait des rejets
 *    incompréhensibles en production. Ces extensions sont listées dans
 *    BLIND_EXTENSIONS, où l'octet-stream est toléré.
 *
 * 2. La correspondance extension → MIME est une défense *secondaire*. La
 *    défense principale reste la liste blanche d'extensions : c'est elle qui
 *    garantit qu'aucun fichier exécutable ne peut être déposé. La vérification
 *    qui compte vraiment ici est DANGEROUS_MIMES, qui refuse un contenu
 *    dangereux quelle que soit l'extension qui l'habille.
 */
final class MimeMap
{
    /**
     * Types MIME refusés quelle que soit l'extension du fichier.
     *
     * C'est le contrôle le plus utile du lot : il attrape le fichier déguisé,
     * celui dont l'extension est irréprochable et le contenu ne l'est pas.
     *
     * @var list<string>
     */
    private const DANGEROUS_MIMES = [
        'text/html',
        'application/xhtml+xml',
        'text/x-php',
        'application/x-php',
        'application/x-httpd-php',
        'application/x-httpd-php-source',
        'text/x-python',
        'text/x-script.python',
        'application/x-python-code',
        'text/x-perl',
        'text/x-ruby',
        'text/x-shellscript',
        'application/x-shellscript',
        'text/x-msdos-batch',
        'application/x-executable',
        'application/x-pie-executable',
        'application/x-sharedlib',
        'application/x-object',
        'application/x-dosexec',
        'application/x-msdownload',
        'application/vnd.microsoft.portable-executable',
        'application/x-mach-binary',
        'application/java-archive',
        'application/x-java-applet',
        'application/x-bytecode.python',
    ];

    /**
     * Extensions pour lesquelles `application/octet-stream` est toléré, parce
     * que les bases magic anciennes ne savent pas les identifier.
     *
     * @var list<string>
     */
    private const BLIND_EXTENSIONS = [
        'avif', 'webp', 'm4a', 'ogg', 'mp4', 'webm',
        'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp',
        'doc', 'xls', 'ppt', 'rtf',
    ];

    /**
     * Types MIME acceptables par extension.
     *
     * Plusieurs valeurs par extension : une même famille de fichiers est
     * identifiée différemment selon la version de libmagic.
     *
     * @var array<string, list<string>>
     */
    private const MIMES = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png', 'image/apng'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif', 'image/heif'],
        'svg' => ['image/svg+xml'],

        'pdf' => ['application/pdf'],

        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2'],
        'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/CDFV2'],

        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
        ],
        'xlsx' => [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
        ],
        'pptx' => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/zip',
        ],

        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'odp' => ['application/vnd.oasis.opendocument.presentation', 'application/zip'],

        'rtf' => ['application/rtf', 'text/rtf'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],

        'zip' => ['application/zip'],

        'mp3' => ['audio/mpeg'],
        'm4a' => ['audio/mp4', 'audio/x-m4a'],
        'ogg' => ['audio/ogg', 'video/ogg', 'application/ogg'],

        'mp4' => ['video/mp4'],
        'webm' => ['video/webm'],
    ];

    /**
     * Extensions traitées comme des images matricielles.
     *
     * Le SVG en est volontairement absent : ce n'est pas une image matricielle,
     * `getimagesize()` ne sait pas le lire, et il suit un parcours de
     * validation distinct.
     *
     * @var list<string>
     */
    private const RASTER_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    /**
     * Type MIME réel d'un fichier, déduit de son contenu.
     *
     * L'API objet de finfo est utilisée plutôt que les fonctions procédurales :
     * `finfo_close()` est déprécié depuis PHP 8.5, et l'objet est libéré par le
     * ramasse-miettes de toute façon depuis PHP 8.1.
     *
     * @return string Chaîne vide si la détection est indisponible.
     */
    public static function detect(string $path): string
    {
        static $finfo = null;

        if ($finfo === null) {
            try {
                $finfo = new \finfo(FILEINFO_MIME_TYPE);
            } catch (\Throwable) {
                $finfo = false;
            }
        }

        if ($finfo === false) {
            return '';
        }

        $mime = @$finfo->file($path);

        return is_string($mime) ? $mime : '';
    }

    /**
     * Le type MIME est-il dangereux en lui-même ?
     */
    public static function isDangerous(string $mime): bool
    {
        return in_array(strtolower($mime), self::DANGEROUS_MIMES, true);
    }

    /**
     * Le type MIME réel est-il cohérent avec l'extension annoncée ?
     *
     * Une extension inconnue de la table retourne true : la table ne prétend
     * pas être exhaustive, et c'est la liste blanche d'extensions qui décide de
     * ce qui entre. Refuser ici bloquerait toute extension légitime ajoutée
     * dans la configuration d'un projet sans être déclarée ici.
     */
    public static function matches(string $extension, string $mime): bool
    {
        $extension = strtolower($extension);
        $mime = strtolower($mime);

        if (!isset(self::MIMES[$extension])) {
            return true;
        }

        if (in_array($mime, self::MIMES[$extension], true)) {
            return true;
        }

        return $mime === 'application/octet-stream'
            && in_array($extension, self::BLIND_EXTENSIONS, true);
    }

    /**
     * L'extension désigne-t-elle une image matricielle ?
     */
    public static function isRaster(string $extension): bool
    {
        return in_array(strtolower($extension), self::RASTER_EXTENSIONS, true);
    }

    /**
     * Type MIME de référence d'une extension, pour l'en-tête d'une réponse.
     *
     * Sert à servir un fichier avec un `Content-Type` que l'on maîtrise, plutôt
     * qu'un type déduit du contenu par le navigateur.
     */
    public static function contentType(string $extension): string
    {
        return self::MIMES[strtolower($extension)][0] ?? 'application/octet-stream';
    }
}
