<?php

namespace Goldofiles;

use Goldofiles\Files\FileManager;
use Goldofiles\Files\PathResolver;
use Goldofiles\Files\ThumbnailException;
use Goldofiles\Files\Thumbnailer;
use Goldofiles\Http\Csrf;
use Goldofiles\Http\ExceptionHandler;
use Goldofiles\Http\Feedback;
use Goldofiles\Http\HttpException;
use Goldofiles\Http\NodePresenter;
use Goldofiles\Http\Request;
use Goldofiles\Http\Response;
use Goldofiles\Security\Validator;
use Goldofiles\Storage\LocalStorage;
use Goldofiles\Storage\StorageInterface;
use Goldofiles\Update\GitHubClient;
use Goldofiles\Update\Updater;
use Throwable;

/**
 * Assemblage du composant et routage des actions.
 *
 * Point d'entrée unique : les scripts publics (`browse.php`, `api.php`,
 * `upload.php`) ne font qu'instancier cette classe et lui passer la requête.
 * Toute la plomberie — contrôle d'accès, CSRF, traduction des exceptions —
 * tient ici, et aucun script public ne peut l'oublier par distraction.
 *
 * L'ordre des gardes n'est pas négociable et vaut d'être lu comme tel :
 * authentification, puis méthode HTTP, puis CSRF, puis permission, puis
 * seulement l'action. Une action mutante atteinte en GET n'arrive jamais au
 * contrôle CSRF, et une action quelconque n'est jamais atteinte sans
 * authentification.
 */
final class App
{
    private readonly StorageInterface $storage;
    private readonly Thumbnailer $thumbnailer;
    private readonly FileManager $files;
    private readonly NodePresenter $presenter;
    private readonly ExceptionHandler $errors;
    private readonly Csrf $csrf;
    private readonly Logger $logger;

    /**
     * Actions qui modifient l'état : POST et jeton CSRF obligatoires.
     *
     * Liste explicite plutôt que déduction depuis la méthode reçue : c'est la
     * liste qui décide, pas la requête. Une action mutante appelée en GET est
     * refusée au lieu d'être exécutée sans contrôle.
     *
     * @var list<string>
     */
    private const MUTATIONS = ['upload', 'mkdir', 'rename', 'move', 'copy', 'delete', 'update'];

    private ?Updater $updater;

    public function __construct(private readonly Config $config, ?Updater $updater = null)
    {
        $this->updater = $updater;
        $this->logger = Logger::fromConfig($config);
        $this->storage = $this->createStorage();
        $this->thumbnailer = new Thumbnailer($this->storage, $config);
        $this->files = new FileManager($this->storage, $config, new Validator($config), $this->thumbnailer);
        $this->presenter = new NodePresenter($this->storage, $this->thumbnailer);
        $this->errors = new ExceptionHandler($this->logger);
        $this->csrf = new Csrf();
    }

    /**
     * Construit l'application depuis un fichier de configuration.
     */
    public static function fromConfigFile(string $file): self
    {
        return new self(Config::fromFile($file));
    }

    /**
     * Traite une requête d'API et retourne la réponse.
     *
     * Aucune exception ne s'échappe : tout ce qui remonte est traduit en
     * réponse JSON portant un message affichable. Une erreur silencieuse côté
     * navigateur serait pire qu'une erreur explicite.
     */
    public function handle(Request $request): Response
    {
        try {
            $this->authorize();

            $action = $request->action();

            if (in_array($action, self::MUTATIONS, true)) {
                if (!$request->isPost()) {
                    throw HttpException::badRequest('Action invalide.', "Action mutante « {$action} » reçue en GET.");
                }

                $this->csrf->check($request);
            }

            return match ($action) {
                'list' => $this->list($request),
                'thumb' => $this->thumb($request),
                'download' => $this->download($request),
                'upload' => $this->upload($request),
                'mkdir' => $this->mkdir($request),
                'rename' => $this->rename($request),
                'move' => $this->move($request),
                'copy' => $this->copy($request),
                'delete' => $this->delete($request),
                'version' => $this->version(),
                'update' => $this->update(),
                default => throw HttpException::badRequest('Action inconnue.', "Action « {$action} »."),
            };
        } catch (Throwable $exception) {
            return $this->errors->toResponse($exception);
        }
    }

    /**
     * Vérifie le contrôle d'accès fourni par le projet hôte.
     *
     * @throws HttpException
     */
    public function authorize(): void
    {
        $auth = $this->config->get('auth');

        if (!is_callable($auth) || $auth() !== true) {
            throw HttpException::forbidden(
                'Vous n\'avez pas accès à la médiathèque.',
                'Contrôle d\'accès refusé par la fonction « auth ».'
            );
        }
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function csrf(): Csrf
    {
        return $this->csrf;
    }

    public function files(): FileManager
    {
        return $this->files;
    }

    /**
     * Service de mise à jour, construit à la demande : la plupart des requêtes
     * n'en ont pas besoin.
     */
    public function updater(): Updater
    {
        return $this->updater ??= new Updater(
            dirname(__DIR__),
            Version::NUMBER,
            new GitHubClient(
                (string) $this->config->get('update.repository'),
                is_string($this->config->get('update.token')) ? $this->config->get('update.token') : null
            )
        );
    }

    /**
     * Le bouton de mise à jour doit-il être proposé ?
     *
     * Jamais sur une copie de travail : le paquet n'en contient qu'une partie,
     * et les fichiers absents de l'archive seraient supprimés.
     */
    public function updateAvailable(): bool
    {
        return $this->config->bool('update.enabled') && $this->updater()->estInstallation();
    }

    public function presenter(): NodePresenter
    {
        return $this->presenter;
    }

    public function errors(): ExceptionHandler
    {
        return $this->errors;
    }

    /* ----------------------------------------------------------------
     * Actions
     * ---------------------------------------------------------------- */

    private function list(Request $request): Response
    {
        $type = $this->resolveType($request);
        $racine = $this->config->typeRoot($type);
        $dir = $this->confinedPath($request);

        // Le dossier de confinement est créé s'il manque : il vient de la
        // configuration, pas d'une saisie, et sans lui la médiathèque serait
        // inutilisable jusqu'à une intervention manuelle sur le serveur.
        if ($racine !== '' && !$this->storage->exists($racine)) {
            $this->storage->createDir($racine);
        }

        $contents = $this->files->browse($dir, $type);

        return Response::ok([
            'path' => $dir,
            'breadcrumb' => $this->breadcrumb($dir, $racine),
            'dirs' => $this->presenter->collection($contents['dirs']),
            'files' => $this->presenter->collection($contents['files']),
            'tree' => $this->files->tree($racine),
            'permissions' => $this->config->get('permissions'),
        ]);
    }

    private function thumb(Request $request): Response
    {
        try {
            $thumbnail = $this->thumbnailer->render($request->path());
        } catch (ThumbnailException $e) {
            throw HttpException::notFound('Aperçu indisponible.', $e->getMessage());
        }

        // Cache long côté navigateur : l'URL porte la date de modification du
        // fichier source, elle change donc dès que l'image change.
        return Response::file($thumbnail->contents, $thumbnail->mime, 'apercu', true, 86400);
    }

    private function download(Request $request): Response
    {
        $path = $request->path();
        $node = $this->storage->node($path);

        if ($node->isDir) {
            throw HttpException::badRequest('Un dossier ne peut pas être téléchargé.');
        }

        return Response::file(
            $this->storage->read($path),
            \Goldofiles\Files\MimeMap::contentType($node->extension()),
            $node->name
        );
    }

    private function upload(Request $request): Response
    {
        $dir = $this->confinedPath($request);
        $type = $this->resolveType($request);
        $uploads = $request->uploadedFiles('files');

        if ($uploads === []) {
            throw HttpException::badRequest('Aucun fichier reçu.');
        }

        $created = [];
        $rejected = [];

        // Un lot est traité fichier par fichier : le refus de l'un ne doit pas
        // annuler le dépôt des autres, sans quoi une sélection de vingt images
        // échoue entièrement parce que la dernière est trop lourde.
        foreach ($uploads as $upload) {
            try {
                $created[] = $this->presenter->one($this->files->upload($upload, $dir, $type));
            } catch (Throwable $e) {
                $rejected[] = [
                    'name' => PathResolver::segment($upload->clientName),
                    'reason' => $this->errors->toHttpException($e)->feedback()->message,
                ];
            }
        }

        return Response::ok(
            ['files' => $created, 'rejected' => $rejected],
            $this->uploadFeedback(count($created), $rejected)
        );
    }

    private function mkdir(Request $request): Response
    {
        $node = $this->files->createDir($this->confinedPath($request), $request->string('name'));

        return Response::ok(
            ['dir' => $this->presenter->one($node)],
            Feedback::success("Dossier « {$node->name} » créé.")
        );
    }

    private function rename(Request $request): Response
    {
        $node = $this->files->rename($this->confinedPath($request), $request->string('name'));

        return Response::ok(
            ['node' => $this->presenter->one($node)],
            Feedback::success("Renommé en « {$node->name} ».")
        );
    }

    private function move(Request $request): Response
    {
        $node = $this->files->move($this->confinedPath($request), $this->confinedPath($request, 'target'));

        return Response::ok(
            ['node' => $this->presenter->one($node)],
            Feedback::success("« {$node->name} » déplacé.")
        );
    }

    private function copy(Request $request): Response
    {
        $node = $this->files->copy($this->confinedPath($request), $this->confinedPath($request, 'target'));

        return Response::ok(
            ['node' => $this->presenter->one($node)],
            Feedback::success("« {$node->name} » copié.")
        );
    }

    private function delete(Request $request): Response
    {
        $path = $this->confinedPath($request);
        $name = basename($path);

        $this->files->delete($path);

        return Response::ok([], Feedback::success("« {$name} » supprimé."));
    }

    private function version(): Response
    {
        $this->requireUpdate();
        $etat = $this->updater()->verifier();

        return Response::ok(
            $etat,
            $etat['disponible']
                ? null
                : Feedback::info("Goldofiles est à jour ({$etat['courante']}).")
        );
    }

    private function update(): Response
    {
        $this->requireUpdate();
        $resultat = $this->updater()->installer();

        return Response::ok(
            $resultat,
            Feedback::success("Goldofiles est passé de la version {$resultat['avant']} à la {$resultat['apres']}.")
        );
    }

    /**
     * @throws HttpException
     */
    private function requireUpdate(): void
    {
        if (!$this->updateAvailable()) {
            throw HttpException::forbidden(
                'La mise à jour n\'est pas disponible ici.',
                'Mise à jour désactivée, ou dossier de travail.'
            );
        }
    }

    /* ----------------------------------------------------------------
     * Utilitaires
     * ---------------------------------------------------------------- */

    /**
     * Message de synthèse d'un dépôt de lot.
     *
     * @param list<array{name: string, reason: string}> $rejected
     */
    private function uploadFeedback(int $created, array $rejected): Feedback
    {
        if ($rejected === []) {
            return Feedback::success($created > 1 ? "{$created} fichiers déposés." : 'Fichier déposé.');
        }

        if ($created === 0) {
            return Feedback::error(
                count($rejected) === 1
                    ? $rejected[0]['reason']
                    : count($rejected) . ' fichiers refusés.'
            );
        }

        return Feedback::warning(sprintf(
            '%d fichier%s déposé%s, %d refusé%s.',
            $created,
            $created > 1 ? 's' : '',
            $created > 1 ? 's' : '',
            count($rejected),
            count($rejected) > 1 ? 's' : ''
        ));
    }

    /**
     * Chemin demandé, confiné à la racine du type d'ouverture.
     *
     * Le contrôle est fait ici, pour *toutes* les actions, et non dans la
     * seule action de listing. Confiner l'affichage sans confiner les
     * opérations donnerait une barrière décorative : le chemin d'un dossier
     * hors périmètre reste devinable, et un renommage ou une suppression
     * l'atteindraient sans rien rencontrer.
     *
     * @throws HttpException Si le chemin sort de la racine du type.
     */
    private function confinedPath(Request $request, string $key = 'path'): string
    {
        $path = $request->path($key);
        $racine = $this->config->typeRoot($this->resolveType($request));

        if ($racine === '') {
            return $path;
        }

        if ($path === '') {
            return $racine;
        }

        if ($path === $racine || str_starts_with($path, $racine . '/')) {
            return $path;
        }

        throw HttpException::notFound(
            'Ce dossier n\'est pas accessible depuis cette fenêtre.',
            "Chemin « {$path} » hors de la racine « {$racine} » du type."
        );
    }

    /**
     * Type d'ouverture demandé, validé contre la configuration.
     *
     * @throws HttpException
     */
    private function resolveType(Request $request): string
    {
        $type = $request->type();

        if (!$this->config->hasType($type)) {
            throw HttpException::badRequest('Type de fichier non pris en charge.', "Type « {$type} » inconnu.");
        }

        return $type;
    }

    /**
     * Fil d'Ariane du chemin courant.
     *
     * @return list<array{name: string, path: string}>
     */
    private function breadcrumb(string $path, string $racine): array
    {
        $trail = [[
            'name' => (string) $this->config->get('ui.title', 'Médiathèque'),
            'path' => $racine,
        ]];

        // Le fil part de la racine du type, pas de celle du stockage : afficher
        // les dossiers parents donnerait des maillons sur lesquels la
        // navigation serait refusée.
        $relatif = $racine === '' ? $path : trim(substr($path, strlen($racine)), '/');

        if ($relatif === '') {
            return $trail;
        }

        $courant = $racine;

        foreach (explode('/', $relatif) as $segment) {
            $courant = $courant === '' ? $segment : $courant . '/' . $segment;
            $trail[] = ['name' => $segment, 'path' => $courant];
        }

        return $trail;
    }

    /**
     * Instancie le driver de stockage déclaré.
     *
     * Un seul driver existe à ce jour. Le `match` est là pour que l'ajout d'un
     * driver objet se fasse à un endroit identifiable, et pour qu'un nom de
     * driver inconnu échoue explicitement plutôt que de retomber en silence sur
     * le stockage local.
     */
    private function createStorage(): StorageInterface
    {
        $driver = (string) $this->config->get('storage.driver', 'local');

        return match ($driver) {
            'local' => new LocalStorage(
                (string) $this->config->get('storage.root'),
                (string) $this->config->get('storage.url'),
                $this->config->int('storage.dir_permissions', 0755),
                $this->config->int('storage.file_permissions', 0644),
            ),
            default => throw new \InvalidArgumentException("Driver de stockage inconnu : « {$driver} »."),
        };
    }
}
