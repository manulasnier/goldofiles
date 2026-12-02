<?php

namespace Goldofiles\Files;

use Goldofiles\Config;
use Goldofiles\Http\HttpException;
use Goldofiles\Security\CheckedUpload;
use Goldofiles\Security\Validator;
use Goldofiles\Storage\Node;
use Goldofiles\Storage\StorageInterface;

/**
 * Opérations métier de la médiathèque.
 *
 * Couche intermédiaire entre le contrôleur HTTP, qui ne fait que traduire des
 * requêtes, et le stockage, qui ne fait que déplacer des octets. C'est ici que
 * vivent les règles : ce qu'on a le droit de faire, ce qui est visible, ce qui
 * arrive quand un nom est déjà pris.
 *
 * Toutes les méthodes reçoivent des chemins déjà validés par PathResolver via
 * la couche HTTP. Elles ajoutent une garde propre : le dossier de cache des
 * vignettes est traité comme s'il n'existait pas, en lecture comme en écriture.
 * Sans cela, on pourrait renommer, déplacer ou vider le cache depuis
 * l'interface, avec des effets difficiles à diagnostiquer.
 */
final class FileManager
{
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly Config $config,
        private readonly Validator $validator,
        private readonly Thumbnailer $thumbnailer,
    ) {
    }

    /**
     * Contenu d'un dossier, filtré et trié pour l'affichage.
     *
     * @param string $type Type d'ouverture, qui détermine les extensions visibles.
     * @return array{dirs: list<Node>, files: list<Node>}
     */
    public function browse(string $dir, string $type): array
    {
        $this->assertReadable($dir);

        $extensions = $this->config->extensions($type);
        $dirs = [];
        $files = [];

        foreach ($this->storage->list($dir) as $node) {
            if ($this->isHidden($node)) {
                continue;
            }

            if ($node->isDir) {
                $dirs[] = $node;

                continue;
            }

            // Ouvrir la médiathèque depuis le bouton « image » de CKEditor et y
            // voir des archives ZIP n'aide personne. Le filtre par type reprend
            // le comportement de KCFinder.
            if ($extensions !== [] && !in_array($node->extension(), $extensions, true)) {
                continue;
            }

            $files[] = $node;
        }

        usort($dirs, $this->byName(...));
        usort($files, $this->byName(...));

        return ['dirs' => $dirs, 'files' => $files];
    }

    /**
     * Arborescence des dossiers, pour le panneau latéral.
     *
     * @return list<array{path: string, name: string, children: list<mixed>}>
     */
    public function tree(string $dir = '', int $depth = 3): array
    {
        if ($depth <= 0) {
            return [];
        }

        $branches = [];

        foreach ($this->storage->list($dir) as $node) {
            if (!$node->isDir || $this->isHidden($node)) {
                continue;
            }

            $branches[] = [
                'path' => $node->path,
                'name' => $node->name,
                'children' => $this->tree($node->path, $depth - 1),
            ];
        }

        usort($branches, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $branches;
    }

    /**
     * Dépose un fichier et retourne le nœud créé.
     *
     * @throws HttpException
     */
    public function upload(UploadedFile $file, string $dir, string $type): Node
    {
        $this->assertAllowed('files.upload', 'Le dépôt de fichiers est désactivé.');
        $this->assertWritable($dir);
        $this->assertDirExists($dir);

        $checked = $this->validator->check($file, $type);
        $name = $this->resolveCollision($dir, $checked->name);
        $path = PathResolver::join($dir, $name);

        $this->store($checked, $path);

        return $this->storage->node($path);
    }

    /**
     * Crée un sous-dossier.
     *
     * @throws HttpException
     */
    public function createDir(string $dir, string $rawName): Node
    {
        $this->assertAllowed('dirs.create', 'La création de dossiers est désactivée.');
        $this->assertWritable($dir);
        $this->assertDirExists($dir);

        $name = PathResolver::segment($rawName);
        $path = PathResolver::join($dir, $name);

        if ($this->storage->exists($path)) {
            throw HttpException::conflict("Un élément nommé « {$name} » existe déjà ici.");
        }

        $this->storage->createDir($path);

        return $this->storage->node($path);
    }

    /**
     * Renomme un fichier ou un dossier.
     *
     * @throws HttpException
     */
    public function rename(string $path, string $rawName): Node
    {
        $this->assertExists($path);
        $this->assertWritable($path);

        $isDir = $this->storage->isDir($path);
        $this->assertAllowed(
            $isDir ? 'dirs.rename' : 'files.rename',
            'Le renommage est désactivé.'
        );

        $name = PathResolver::segment($rawName);

        if (!$isDir) {
            $this->assertExtensionUnchanged($path, $name);
        }

        $parent = $this->parentOf($path);
        $destination = PathResolver::join($parent, $name);

        if ($destination === $path) {
            return $this->storage->node($path);
        }

        if ($this->storage->exists($destination)) {
            throw HttpException::conflict("Un élément nommé « {$name} » existe déjà ici.");
        }

        $this->thumbnailer->forget($path);
        $this->storage->move($path, $destination);

        return $this->storage->node($destination);
    }

    /**
     * Déplace un élément vers un autre dossier.
     *
     * @throws HttpException
     */
    public function move(string $path, string $targetDir): Node
    {
        $this->assertExists($path);
        $this->assertWritable($path);
        $this->assertWritable($targetDir);
        $this->assertDirExists($targetDir);
        $this->assertAllowed('files.move', 'Le déplacement est désactivé.');
        $this->assertNotIntoItself($path, $targetDir);

        $destination = PathResolver::join($targetDir, basename($path));

        if ($this->storage->exists($destination)) {
            throw HttpException::conflict('Un élément du même nom existe déjà dans le dossier de destination.');
        }

        $this->thumbnailer->forget($path);
        $this->storage->move($path, $destination);

        return $this->storage->node($destination);
    }

    /**
     * Copie un élément vers un autre dossier.
     *
     * @throws HttpException
     */
    public function copy(string $path, string $targetDir): Node
    {
        $this->assertExists($path);
        $this->assertReadable($path);
        $this->assertWritable($targetDir);
        $this->assertDirExists($targetDir);
        $this->assertAllowed('files.copy', 'La copie est désactivée.');
        $this->assertNotIntoItself($path, $targetDir);

        $name = $this->resolveCollision($targetDir, basename($path));
        $destination = PathResolver::join($targetDir, $name);

        $this->storage->copy($path, $destination);

        return $this->storage->node($destination);
    }

    /**
     * Supprime un fichier ou un dossier.
     *
     * @throws HttpException
     */
    public function delete(string $path): void
    {
        $this->assertExists($path);
        $this->assertWritable($path);

        $isDir = $this->storage->isDir($path);

        $this->assertAllowed(
            $isDir ? 'dirs.delete' : 'files.delete',
            $isDir ? 'La suppression de dossiers est désactivée.' : 'La suppression de fichiers est désactivée.'
        );

        // L'oubli vient après le contrôle de permission — une suppression
        // refusée ne doit rien purger — mais avant la suppression elle-même :
        // ensuite, plus personne ne connaît le chemin d'origine et les
        // vignettes resteraient orphelines pour toujours.
        $this->thumbnailer->forget($path);

        if ($isDir) {
            $this->storage->deleteDir($path);

            return;
        }

        $this->storage->delete($path);
    }

    /**
     * Écrit le fichier validé dans le stockage.
     *
     * Deux voies : par flux quand le contenu d'origine est conservé, ce qui
     * évite de charger le fichier en mémoire, et par chaîne quand la validation
     * l'a réécrit — le cas d'un SVG assaini.
     */
    private function store(CheckedUpload $checked, string $path): void
    {
        if ($checked->isRewritten()) {
            $this->storage->write($path, (string) $checked->contents);

            return;
        }

        $stream = fopen($checked->sourcePath, 'rb');

        if ($stream === false) {
            throw HttpException::internal('Ouverture du fichier temporaire impossible.');
        }

        try {
            $this->storage->writeStream($path, $stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Trouve un nom libre quand celui demandé est déjà pris.
     *
     * `photo.jpg` devient `photo-1.jpg`, puis `photo-2.jpg`. Écraser
     * silencieusement un média déjà référencé dans des contenus publiés est
     * rarement l'intention, et l'ancien fichier est irrécupérable.
     *
     * @throws HttpException Si `upload.overwrite` est actif, le nom est rendu tel quel.
     */
    private function resolveCollision(string $dir, string $name): string
    {
        if ($this->config->bool('upload.overwrite')) {
            return $name;
        }

        if (!$this->storage->exists(PathResolver::join($dir, $name))) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $base = $extension === '' ? $name : substr($name, 0, -(strlen($extension) + 1));

        for ($index = 1; $index <= 999; $index++) {
            $candidate = $extension === ''
                ? "{$base}-{$index}"
                : "{$base}-{$index}.{$extension}";

            if (!$this->storage->exists(PathResolver::join($dir, $candidate))) {
                return $candidate;
            }
        }

        throw HttpException::conflict('Trop de fichiers portent déjà ce nom.');
    }

    /**
     * Interdit de changer l'extension par un renommage.
     *
     * Sans cette garde, la liste blanche du dépôt serait contournable en deux
     * temps : déposer `charge.txt`, accepté, puis le renommer `charge.php`.
     * KCFinder avait dû ajouter `denyExtensionRename` pour la même raison.
     *
     * @throws HttpException
     */
    private function assertExtensionUnchanged(string $path, string $newName): void
    {
        $before = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $after = strtolower(pathinfo($newName, PATHINFO_EXTENSION));

        if ($before !== $after) {
            throw HttpException::badRequest(
                'L\'extension d\'un fichier ne peut pas être modifiée.',
                "Tentative de renommage « {$before} » vers « {$after} »."
            );
        }
    }

    /**
     * Interdit de déplacer un dossier dans lui-même ou dans sa descendance.
     *
     * L'opération détacherait la branche de l'arborescence : le dossier
     * deviendrait inaccessible tout en occupant l'espace disque.
     *
     * @throws HttpException
     */
    private function assertNotIntoItself(string $path, string $targetDir): void
    {
        if ($targetDir === $path || str_starts_with($targetDir . '/', $path . '/')) {
            throw HttpException::badRequest('Un dossier ne peut pas être déplacé dans lui-même.');
        }

        if ($this->parentOf($path) === $targetDir) {
            throw HttpException::badRequest('L\'élément est déjà dans ce dossier.');
        }
    }

    /**
     * @throws HttpException
     */
    private function assertExists(string $path): void
    {
        if ($path === '' || !$this->storage->exists($path)) {
            throw HttpException::notFound('Cet élément n\'existe plus.');
        }
    }

    /**
     * Exige que le dossier de destination existe déjà.
     *
     * Sans ce contrôle, déposer un fichier vers un chemin inventé crée
     * l'arborescence au passage : `writeStream()` s'appuie sur un `mkdir`
     * récursif pour garantir le dossier parent. Deux conséquences, la seconde
     * bien plus gênante que la première — une faute de frappe sème des dossiers
     * parasites, et surtout la permission `dirs.create` devient contournable :
     * il suffit de déposer vers `a/b/c` pour créer trois dossiers alors que la
     * création est refusée par la configuration.
     *
     * @throws HttpException
     */
    private function assertDirExists(string $dir): void
    {
        if ($dir === '') {
            return;
        }

        if (!$this->storage->isDir($dir)) {
            throw HttpException::notFound(
                'Le dossier de destination n\'existe pas.',
                "Dossier de destination absent : {$dir}"
            );
        }
    }

    /**
     * @throws HttpException
     */
    private function assertAllowed(string $permission, string $message): void
    {
        if (!$this->config->bool('permissions.' . $permission)) {
            throw HttpException::forbidden($message);
        }
    }

    /**
     * Le cache des vignettes n'est pas un dossier de la médiathèque.
     *
     * @throws HttpException
     */
    private function assertReadable(string $path): void
    {
        if ($this->isInCache($path)) {
            throw HttpException::notFound('Ce dossier n\'existe pas.', "Accès au cache refusé : {$path}");
        }
    }

    /**
     * @throws HttpException
     */
    private function assertWritable(string $path): void
    {
        $this->assertReadable($path);
    }

    /**
     * Le chemin est-il dans le cache des vignettes ?
     */
    private function isInCache(string $path): bool
    {
        $cache = trim((string) $this->config->get('thumbnails.dir', '.goldofiles-cache'), '/');

        return $path === $cache || str_starts_with($path, $cache . '/');
    }

    /**
     * Les entrées masquées ne sont jamais listées.
     *
     * Le point de tête couvre d'un coup le cache des vignettes, le `.thumbs`
     * laissé par KCFinder sur les projets migrés, et les fichiers système des
     * postes de travail.
     */
    private function isHidden(Node $node): bool
    {
        return str_starts_with($node->name, '.');
    }

    /**
     * Chemin logique du dossier parent.
     */
    private function parentOf(string $path): string
    {
        $position = strrpos($path, '/');

        return $position === false ? '' : substr($path, 0, $position);
    }

    /**
     * Tri naturel insensible à la casse.
     *
     * `strnatcasecmp` et non `strcmp` : sans lui, « photo10.jpg » se range
     * avant « photo2.jpg », ce qui n'a de sens pour personne.
     */
    private function byName(Node $a, Node $b): int
    {
        return strnatcasecmp($a->name, $b->name);
    }
}
