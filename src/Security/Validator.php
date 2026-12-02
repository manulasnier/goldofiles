<?php

namespace Goldofiles\Security;

use Goldofiles\Config;
use Goldofiles\Files\MimeMap;
use Goldofiles\Files\PathResolver;
use Goldofiles\Files\UploadedFile;

/**
 * Validation d'un fichier déposé.
 *
 * L'ordre des contrôles n'est pas indifférent : on va du moins coûteux au plus
 * coûteux, et surtout du plus décisif au plus accessoire. La liste blanche
 * d'extensions passe avant toute lecture du contenu — inutile d'analyser un
 * fichier qui n'a de toute façon pas le droit d'entrer.
 *
 * Le SVG suit une branche séparée, décidée par la clé de configuration `svg`.
 * La raison est technique : la détection finfo d'un SVG dépend de la base
 * magic du serveur et retombe fréquemment sur `text/xml`, voire `text/html` —
 * qui figure dans la liste des types dangereux. Passer un SVG par le contrôle
 * MIME générique reviendrait à refuser des fichiers légitimes sur certains
 * serveurs et pas sur d'autres. La validation structurelle de SvgSanitizer,
 * qui exige un XML analysable dont la racine est `<svg>`, est de toute façon
 * un contrôle plus fort qu'un verdict de libmagic.
 */
final class Validator
{
    public function __construct(
        private readonly Config $config,
        private readonly SvgSanitizer $svgSanitizer = new SvgSanitizer(),
    ) {
    }

    /**
     * Valide un dépôt pour un type d'ouverture donné.
     *
     * @param string $type Type déclaré dans `types`, ex. « images ».
     * @throws ValidationException Fichier non conforme, message affichable.
     * @throws UnsafeFileException Contenu jugé dangereux, message à journaliser.
     */
    public function check(UploadedFile $file, string $type): CheckedUpload
    {
        $this->assertNoUploadError($file);
        $this->assertSize($file);

        if (!$this->config->hasType($type)) {
            throw new ValidationException('Type de fichier non pris en charge.');
        }

        $name = PathResolver::segment($file->clientName);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if ($extension === '') {
            throw new ValidationException('Fichier sans extension : dépôt refusé.');
        }

        $this->assertExtensionAllowed($extension, $type);

        if ($extension === 'svg') {
            return $this->checkSvg($file, $name);
        }

        $mime = MimeMap::detect($file->path);

        if (MimeMap::isDangerous($mime)) {
            throw new UnsafeFileException("Contenu dangereux déposé sous l'extension « {$extension} ».");
        }

        if (!MimeMap::matches($extension, $mime)) {
            throw new ValidationException(
                "Le contenu du fichier ne correspond pas à son extension « {$extension} »."
            );
        }

        if (MimeMap::isRaster($extension)) {
            $this->assertValidImage($file, $extension);
        }

        return new CheckedUpload($name, $extension, $file->path);
    }

    /**
     * Traduit le code d'erreur PHP du dépôt.
     *
     * @throws ValidationException
     */
    private function assertNoUploadError(UploadedFile $file): void
    {
        if ($file->error === UPLOAD_ERR_OK) {
            return;
        }

        throw new ValidationException(match ($file->error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Fichier trop volumineux.',
            UPLOAD_ERR_PARTIAL => 'Le transfert du fichier a été interrompu.',
            UPLOAD_ERR_NO_FILE => 'Aucun fichier reçu.',
            UPLOAD_ERR_NO_TMP_DIR => 'Dossier temporaire indisponible sur le serveur.',
            UPLOAD_ERR_CANT_WRITE => 'Écriture impossible sur le serveur.',
            UPLOAD_ERR_EXTENSION => 'Dépôt bloqué par une extension PHP.',
            default => 'Échec du dépôt du fichier.',
        });
    }

    /**
     * @throws ValidationException
     */
    private function assertSize(UploadedFile $file): void
    {
        if ($file->size <= 0) {
            throw new ValidationException('Fichier vide.');
        }

        $max = $this->config->int('upload.max_size');

        if ($file->size > $max) {
            throw new ValidationException(sprintf(
                'Fichier trop volumineux : %s pour un maximum de %s.',
                self::formatSize($file->size),
                self::formatSize($max)
            ));
        }
    }

    /**
     * Liste blanche par type, puis liste noire en défense secondaire.
     *
     * @throws ValidationException
     * @throws UnsafeFileException
     */
    private function assertExtensionAllowed(string $extension, string $type): void
    {
        if (in_array($extension, $this->config->deniedExtensions(), true)) {
            // Arriver ici signifie que l'extension est refusée par la liste
            // noire alors qu'elle a peut-être été autorisée dans `types` : la
            // configuration du projet se contredit, et c'est le refus qui
            // l'emporte. L'événement mérite une trace.
            throw new UnsafeFileException("Extension « {$extension} » refusée par la liste noire.");
        }

        if (!in_array($extension, $this->config->extensions($type), true)) {
            throw new ValidationException("Les fichiers « {$extension} » ne sont pas autorisés ici.");
        }
    }

    /**
     * Applique la politique SVG configurée.
     *
     * @throws ValidationException
     * @throws UnsafeFileException
     */
    private function checkSvg(UploadedFile $file, string $name): CheckedUpload
    {
        $policy = (string) $this->config->get('svg');

        if ($policy === 'deny') {
            throw new ValidationException('Les fichiers SVG ne sont pas autorisés.');
        }

        $contents = @file_get_contents($file->path);

        if ($contents === false) {
            throw new ValidationException('Lecture du fichier déposé impossible.');
        }

        if ($policy === 'allow') {
            return new CheckedUpload($name, 'svg', $file->path);
        }

        return new CheckedUpload($name, 'svg', $file->path, $this->svgSanitizer->sanitize($contents));
    }

    /**
     * Vérifie qu'une image matricielle en est bien une, et qu'elle reste dans
     * les dimensions admises.
     *
     * Le contrôle des dimensions n'est pas cosmétique : une image de
     * 60 000 × 60 000 pixels pèse quelques kilo-octets compressée et fait
     * tomber le processus au moment de générer sa vignette. C'est un déni de
     * service à coût nul pour l'attaquant.
     *
     * @throws ValidationException
     */
    private function assertValidImage(UploadedFile $file, string $extension): void
    {
        $info = @getimagesize($file->path);

        if ($info === false) {
            // L'AVIF n'est lisible par getimagesize() qu'à partir de versions
            // récentes de PHP et de libgd. L'échec n'y est donc pas une preuve
            // de malveillance, et le contrôle MIME a déjà eu lieu.
            if ($extension === 'avif') {
                return;
            }

            throw new ValidationException('Ce fichier n\'est pas une image exploitable.');
        }

        [$width, $height] = $info;

        $maxWidth = $this->config->int('upload.max_image_width');
        $maxHeight = $this->config->int('upload.max_image_height');

        if (($maxWidth > 0 && $width > $maxWidth) || ($maxHeight > 0 && $height > $maxHeight)) {
            throw new ValidationException(sprintf(
                'Image trop grande : %d × %d pixels pour un maximum de %d × %d.',
                $width,
                $height,
                $maxWidth,
                $maxHeight
            ));
        }
    }

    /**
     * Formate une taille en octets pour un message destiné à l'utilisateur.
     */
    private static function formatSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' Mo';
        }

        if ($bytes >= 1024) {
            return round($bytes / 1024) . ' Ko';
        }

        return $bytes . ' octets';
    }
}
