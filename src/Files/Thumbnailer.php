<?php

namespace Goldofiles\Files;

use GdImage;
use Goldofiles\Config;
use Goldofiles\Storage\StorageException;
use Goldofiles\Storage\StorageInterface;

/**
 * Génération et mise en cache des vignettes.
 *
 * Les vignettes sont produites **à la demande**, par un point d'entrée HTTP,
 * et non pendant le listing d'un dossier. La différence est sensible : un
 * dossier de deux cents photos jamais ouvert produirait sinon deux cents
 * redimensionnements avant le premier affichage. Ici la liste s'affiche
 * immédiatement et les vignettes arrivent au fil de l'eau, comme n'importe
 * quelle image d'une page web.
 *
 * Le cache vit dans le stockage lui-même, sous un dossier masqué, et passe donc
 * par StorageInterface : le jour où un driver objet est ajouté, les vignettes
 * le suivent sans modification.
 *
 * La clé de cache intègre la date de modification et la taille du fichier
 * source. Remplacer une image par une autre du même nom invalide donc sa
 * vignette automatiquement, sans purge manuelle.
 */
final class Thumbnailer
{
    /**
     * Au-delà de cette taille, le fichier source n'est pas décodé.
     *
     * Garde-fou distinct de celui du dépôt : un projet migré depuis KCFinder
     * contient des fichiers déposés avant l'existence de la moindre limite.
     */
    private const MAX_SOURCE_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private readonly StorageInterface $storage,
        private readonly Config $config,
    ) {
    }

    /**
     * Le fichier peut-il être affiché en vignette ?
     */
    public function supports(string $extension): bool
    {
        $extension = strtolower($extension);

        // Le SVG est son propre aperçu : il est vectoriel, donc déjà léger, et
        // l'afficher dans un <img> ne l'exécute pas.
        if ($extension === 'svg') {
            return true;
        }

        return $this->config->bool('thumbnails.enabled', true)
            && extension_loaded('gd')
            && in_array($extension, $this->decodableExtensions(), true);
    }

    /**
     * Retourne la vignette d'un fichier, depuis le cache ou en la générant.
     *
     * @throws StorageException  Si le fichier source est illisible.
     * @throws ThumbnailException Si l'aperçu ne peut pas être produit.
     */
    public function render(string $path): Thumbnail
    {
        $node = $this->storage->node($path);
        $extension = $node->extension();

        if (!$this->supports($extension)) {
            throw new ThumbnailException('Aucun aperçu disponible pour ce type de fichier.');
        }

        // Le SVG est servi tel quel : le redimensionner n'aurait pas de sens, et
        // il a été assaini au dépôt.
        if ($extension === 'svg') {
            return new Thumbnail($this->storage->read($path), 'image/svg+xml', true);
        }

        $cacheKey = $this->cacheKey($node->path, $node->mtime, $node->size);

        if ($this->storage->exists($cacheKey)) {
            return new Thumbnail($this->storage->read($cacheKey), $this->outputMime(), true);
        }

        $thumbnail = $this->generate($path, $node->size);

        // L'échec d'écriture du cache n'est pas fatal : la vignette est déjà
        // produite, autant la servir. Elle sera simplement régénérée au prochain
        // affichage.
        try {
            $this->storage->write($cacheKey, $thumbnail->contents);
            $this->pruneStaleVariants($node->path, $cacheKey);
        } catch (StorageException) {
            // Volontairement ignoré.
        }

        return $thumbnail;
    }

    /**
     * Produit la vignette à partir du fichier source.
     *
     * @throws ThumbnailException
     */
    private function generate(string $path, int $size): Thumbnail
    {
        if ($size > self::MAX_SOURCE_BYTES) {
            throw new ThumbnailException('Fichier trop volumineux pour un aperçu.');
        }

        $contents = $this->storage->read($path);
        $info = @getimagesizefromstring($contents);

        if ($info === false) {
            throw new ThumbnailException('Fichier image illisible.');
        }

        [$width, $height] = $info;

        $this->assertDecodable($width, $height);

        // L'orientation est lue avant le décodage, tant que le contenu brut est
        // encore là : la relire ensuite imposerait une seconde lecture complète
        // du fichier dans le stockage.
        $orientation = $this->exifOrientation($contents, $info[2]);

        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            throw new ThumbnailException('Décodage de l\'image impossible.');
        }

        unset($contents);

        $source = $this->applyOrientation($source, $orientation);
        $resized = $this->resize($source, imagesx($source), imagesy($source));

        $encoded = $this->encode($resized);

        return new Thumbnail($encoded, $this->outputMime());
    }

    /**
     * Refuse de décoder une image dont la trame dépasserait la mémoire
     * disponible.
     *
     * Une image compressée de quelques kilo-octets peut annoncer
     * 25 000 × 25 000 pixels, soit 2,3 Go une fois décompressée. Sans ce
     * contrôle, l'affichage d'un dossier suffit à faire tomber le processus —
     * et le dépôt n'a pas pu l'empêcher pour les fichiers déjà en place avant
     * l'installation du composant.
     *
     * @throws ThumbnailException
     */
    private function assertDecodable(int $width, int $height): void
    {
        if ($width <= 0 || $height <= 0) {
            throw new ThumbnailException('Dimensions d\'image invalides.');
        }

        // 4 octets par pixel : GD travaille en truecolor avec canal alpha.
        $needed = $width * $height * 4;
        $available = $this->availableMemory();

        if ($available !== null && $needed > $available) {
            throw new ThumbnailException('Image trop grande pour être prévisualisée.');
        }
    }

    /**
     * Mémoire encore allouable, en octets, ou null si aucune limite.
     *
     * Une marge de sécurité est retirée : la copie redimensionnée, les tampons
     * d'encodage et le reste du script vivent dans la même enveloppe.
     */
    private function availableMemory(): ?int
    {
        $limit = self::parseBytes((string) ini_get('memory_limit'));

        if ($limit === null) {
            return null;
        }

        $remaining = $limit - memory_get_usage(true);

        return (int) max(0, $remaining * 0.7);
    }

    /**
     * Convertit une valeur de configuration PHP (« 256M ») en octets.
     *
     * @return int|null null pour une limite absente ou illimitée (« -1 »).
     */
    private static function parseBytes(string $value): ?int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return null;
        }

        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Lit l'orientation EXIF d'un JPEG depuis son contenu brut.
     *
     * @param int $imageType Constante IMAGETYPE_* rendue par getimagesize().
     * @return int Valeur EXIF d'orientation, 1 par défaut (aucune rotation).
     */
    private function exifOrientation(string $contents, int $imageType): int
    {
        if ($imageType !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
            return 1;
        }

        $stream = fopen('php://memory', 'r+b');

        if ($stream === false) {
            return 1;
        }

        fwrite($stream, $contents);
        rewind($stream);

        $exif = @exif_read_data($stream, 'IFD0');
        fclose($stream);

        if (!is_array($exif) || !isset($exif['Orientation'])) {
            return 1;
        }

        return (int) $exif['Orientation'];
    }

    /**
     * Redresse une photo selon son orientation EXIF.
     *
     * Les appareils photo et les téléphones enregistrent l'image dans le sens
     * du capteur et notent la rotation à appliquer en métadonnée. Sans ce
     * traitement, une photo prise à la verticale apparaît couchée dans la
     * médiathèque alors qu'elle est droite partout ailleurs.
     *
     * Seules les trois rotations droites sont traitées. Les orientations
     * miroir (2, 4, 5, 7) sont ignorées : elles ne sont produites par
     * quasiment aucun appareil et demanderaient un retournement en plus.
     */
    private function applyOrientation(GdImage $image, int $orientation): GdImage
    {
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => null,
        };

        if ($rotated === null || $rotated === false) {
            return $image;
        }


        return $rotated;
    }

    /**
     * Redimensionne en conservant les proportions, sans jamais agrandir.
     */
    private function resize(GdImage $source, int $width, int $height): GdImage
    {
        $maxWidth = max(1, $this->config->int('thumbnails.width', 160));
        $maxHeight = max(1, $this->config->int('thumbnails.height', 160));

        $ratio = min($maxWidth / $width, $maxHeight / $height, 1);

        $targetWidth = max(1, (int) round($width * $ratio));
        $targetHeight = max(1, (int) round($height * $ratio));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        // Sans ces deux appels, un PNG ou un WebP transparent ressort sur fond
        // noir : GD remplit la nouvelle image d'opaque par défaut.
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));

        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $target;
    }

    /**
     * Encode la vignette dans le format de sortie retenu.
     *
     * @throws ThumbnailException
     */
    private function encode(GdImage $image): string
    {
        $quality = $this->config->int('thumbnails.quality', 80);

        ob_start();

        $encoded = function_exists('imagewebp')
            ? @imagewebp($image, null, $quality)
            : @imagepng($image, null, 6);

        $contents = (string) ob_get_clean();

        if (!$encoded || $contents === '') {
            throw new ThumbnailException('Encodage de la vignette impossible.');
        }

        return $contents;
    }

    /**
     * Type MIME des vignettes générées.
     *
     * Le WebP est préféré — il pèse nettement moins pour une qualité
     * équivalente — avec repli sur le PNG, qui préserve la transparence.
     */
    private function outputMime(): string
    {
        return function_exists('imagewebp') ? 'image/webp' : 'image/png';
    }

    /**
     * Extensions que GD sait décoder sur cette installation.
     *
     * @return list<string>
     */
    private function decodableExtensions(): array
    {
        $extensions = ['jpg', 'jpeg', 'png', 'gif'];

        if (function_exists('imagecreatefromwebp')) {
            $extensions[] = 'webp';
        }

        if (function_exists('imagecreatefromavif')) {
            $extensions[] = 'avif';
        }

        return $extensions;
    }

    /**
     * Chemin logique de la vignette dans le cache.
     *
     * Le cache **reflète l'arborescence réelle** : la vignette de
     * « images/vue.jpg » vit dans « .goldofiles-cache/images/vue.jpg/ ». Le nom du
     * fichier, lui, est un condensat de la date de modification, de la taille et
     * des réglages de vignette — remplacer une image par une autre du même nom
     * change donc le condensat, et l'ancienne vignette n'est jamais servie à sa
     * place.
     *
     * Ce miroir n'est pas cosmétique : il rend la purge possible. Avec un
     * condensat à plat, on ne pouvait pas retrouver les entrées d'un fichier
     * supprimé, encore moins celles d'un dossier entier — le cache ne faisait
     * que grossir. Ici, purger revient à supprimer le dossier miroir, et la
     * suppression récursive traite le cas d'un dossier sans code particulier.
     */
    private function cacheKey(string $path, int $mtime, int $size): string
    {
        $variante = hash('xxh128', $mtime . '|' . $size . '|' . $this->signature());
        $suffix = $this->outputMime() === 'image/webp' ? 'webp' : 'png';

        return sprintf('%s/%s.%s', $this->cachePath($path), $variante, $suffix);
    }

    /**
     * Dossier de cache reflétant un chemin de la médiathèque.
     */
    private function cachePath(string $path): string
    {
        return $this->cacheDir() . '/' . trim($path, '/');
    }

    /**
     * Racine du cache, relative à la racine du stockage.
     */
    public function cacheDir(): string
    {
        return trim((string) $this->config->get('thumbnails.dir', '.goldofiles-cache'), '/');
    }

    /**
     * Retire les variantes devenues obsolètes d'un même fichier.
     *
     * Le dossier miroir d'un fichier ne doit contenir qu'une variante : la
     * courante. Toute autre correspond à un état révolu de la source — image
     * remplacée, réglages de vignette modifiés — et ne sera jamais resservie,
     * puisque le nom de fichier porte la date de modification, la taille et les
     * réglages.
     *
     * Ce ménage est fait à la génération, et pas seulement aux opérations de
     * l'interface, parce que c'est le seul moment où l'on repasse à coup sûr.
     * Une image remplacée par FTP, par rsync ou par un script du projet ne
     * déclenche aucune action de la médiathèque : sans cela, chaque
     * remplacement laisserait une variante orpheline de plus, indéfiniment.
     */
    private function pruneStaleVariants(string $path, string $courante): void
    {
        $dossier = $this->cachePath($path);

        try {
            foreach ($this->storage->list($dossier) as $variante) {
                if (!$variante->isDir && $variante->path !== $courante) {
                    $this->storage->delete($variante->path);
                }
            }
        } catch (StorageException) {
            // Le cache est déjà à jour ; du ménage en retard ne justifie pas
            // de faire échouer l'affichage d'une vignette.
        }
    }

    /**
     * Oublie les vignettes d'un fichier ou d'un dossier.
     *
     * À appeler *avant* de supprimer, renommer ou déplacer l'original : après
     * coup, le chemin d'origine n'est plus connu de personne et l'entrée reste
     * orpheline pour toujours.
     *
     * Sur un dossier, la suppression récursive emporte les vignettes de toute
     * sa descendance — c'est tout l'intérêt du miroir.
     *
     * L'échec est volontairement silencieux : une vignette qu'on n'a pas réussi
     * à retirer ne justifie pas de faire échouer la suppression du média que
     * l'utilisateur a demandée. Elle occupe quelques kilo-octets, sans plus.
     */
    public function forget(string $path): void
    {
        $path = trim($path, '/');

        if ($path === '') {
            return;
        }

        try {
            $this->storage->deleteDir($this->cachePath($path));
        } catch (StorageException) {
            // Volontairement ignoré.
        }
    }

    /**
     * Signature des réglages de vignette.
     *
     * Changer la taille des vignettes dans la configuration doit invalider le
     * cache : sans cela, les anciennes vignettes resteraient servies à leur
     * ancienne dimension jusqu'à modification de chaque fichier source.
     */
    private function signature(): string
    {
        return $this->config->int('thumbnails.width', 160)
            . 'x' . $this->config->int('thumbnails.height', 160)
            . 'q' . $this->config->int('thumbnails.quality', 80);
    }
}
