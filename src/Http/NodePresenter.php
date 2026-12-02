<?php

namespace Goldofiles\Http;

use Goldofiles\Files\Thumbnailer;
use Goldofiles\Storage\Node;
use Goldofiles\Storage\StorageInterface;

/**
 * Mise en forme des entrées pour l'interface.
 *
 * Le formatage — taille lisible, date en français — est fait côté serveur et
 * non côté navigateur. Deux raisons : la locale du serveur est celle du projet,
 * là où celle du navigateur est celle du poste, et cela évite de dupliquer en
 * JavaScript une logique déjà écrite.
 */
final class NodePresenter
{
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly Thumbnailer $thumbnailer,
    ) {
    }

    /**
     * @param list<Node> $nodes
     * @return list<array<string, mixed>>
     */
    public function collection(array $nodes): array
    {
        return array_map($this->one(...), $nodes);
    }

    /**
     * @return array<string, mixed>
     */
    public function one(Node $node): array
    {
        $extension = $node->extension();

        return [
            'name' => $node->name,
            'path' => $node->path,
            'isDir' => $node->isDir,
            'extension' => $extension,
            'size' => $node->size,
            'sizeLabel' => $node->isDir ? '' : self::formatSize($node->size),
            'mtime' => $node->mtime,
            'dateLabel' => self::formatDate($node->mtime),
            'url' => $node->isDir ? null : $this->storage->url($node->path),
            'thumbUrl' => $this->thumbUrl($node, $extension),
        ];
    }

    /**
     * URL de la vignette, ou null si le fichier n'est pas prévisualisable.
     *
     * L'URL pointe le point d'entrée de l'API, pas le fichier : la vignette est
     * produite au premier affichage puis mise en cache, ce qui évite de générer
     * les aperçus d'un dossier entier avant de pouvoir afficher quoi que ce
     * soit.
     */
    private function thumbUrl(Node $node, string $extension): ?string
    {
        if ($node->isDir || !$this->thumbnailer->supports($extension)) {
            return null;
        }

        return 'api.php?action=thumb&path=' . rawurlencode($node->path) . '&v=' . $node->mtime;
    }

    /**
     * Taille lisible, en unités françaises.
     */
    public static function formatSize(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 1, ',', ' ') . ' Go';
        }

        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1, ',', ' ') . ' Mo';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0, ',', ' ') . ' Ko';
        }

        return $bytes . ' o';
    }

    /**
     * Date au format français.
     */
    public static function formatDate(int $timestamp): string
    {
        return $timestamp > 0 ? date('d/m/Y H:i', $timestamp) : '';
    }
}
