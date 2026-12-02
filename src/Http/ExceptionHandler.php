<?php

namespace Goldofiles\Http;

use Goldofiles\Files\InvalidPathException;
use Goldofiles\Files\ThumbnailException;
use Goldofiles\Logger;
use Goldofiles\Security\UnsafeFileException;
use Goldofiles\Security\ValidationException;
use Goldofiles\Storage\StorageException;
use Goldofiles\Update\UpdateException;
use Throwable;

/**
 * Traduction des exceptions en réponses HTTP.
 *
 * Point unique de décision sur deux questions distinctes, qu'il ne faut pas
 * confondre : **ce que voit l'utilisateur** et **ce qui part au journal**.
 *
 * | Exception            | Utilisateur                    | Journal    |
 * |----------------------|--------------------------------|------------|
 * | ValidationException  | message tel quel                | rien       |
 * | InvalidPathException | message générique               | sécurité   |
 * | UnsafeFileException  | message générique               | sécurité   |
 * | StorageException     | message générique               | erreur     |
 * | UpdateException      | message de l'exception          | erreur     |
 * | Throwable            | message générique               | erreur     |
 *
 * Le principe est constant : plus l'événement est révélateur, moins le
 * navigateur en apprend. Un refus de sécurité ne dit pas *pourquoi* il refuse —
 * l'expliquer reviendrait à donner à l'attaquant le détail du contrôle qu'il
 * vient de heurter — mais il laisse une trace complète côté serveur.
 *
 * ValidationException fait exception, volontairement : « Les fichiers exe ne
 * sont pas autorisés ici » ou « Fichier trop volumineux : 12 Mo pour un maximum
 * de 10 Mo » sont exactement ce que la personne a besoin de lire pour corriger
 * son geste, et n'apprennent rien à un attaquant qu'il ne puisse déduire en
 * trois essais.
 */
final class ExceptionHandler
{
    public function __construct(private readonly Logger $logger)
    {
    }

    /**
     * Convertit n'importe quelle exception en réponse JSON.
     */
    public function toResponse(Throwable $exception): Response
    {
        return Response::failure($this->toHttpException($exception));
    }

    /**
     * Convertit n'importe quelle exception en HttpException, en journalisant
     * ce qui doit l'être.
     */
    public function toHttpException(Throwable $exception): HttpException
    {
        if ($exception instanceof HttpException) {
            // Une HttpException 5xx signale un incident technique déjà
            // caractérisé ; les 4xx sont des refus attendus, sans intérêt pour
            // le journal.
            if ($exception->status() >= 500) {
                $this->logger->error($exception->getMessage());
            }

            return $exception;
        }

        if ($exception instanceof ValidationException) {
            return HttpException::badRequest($exception->getMessage());
        }

        if ($exception instanceof UnsafeFileException) {
            $this->logger->security($exception->getMessage());

            return HttpException::badRequest('Ce fichier a été refusé.');
        }

        if ($exception instanceof InvalidPathException) {
            $this->logger->security('Chemin refusé : ' . $exception->getMessage());

            return HttpException::badRequest('Chemin invalide.');
        }

        if ($exception instanceof ThumbnailException) {
            return HttpException::notFound('Aperçu indisponible.', $exception->getMessage());
        }

        if ($exception instanceof UpdateException) {
            $this->logger->error('Mise à jour : ' . $exception->getMessage());

            return new HttpException(502, Feedback::error($exception->userMessage), $exception->getMessage(), $exception);
        }

        if ($exception instanceof StorageException) {
            $this->logger->error('Stockage : ' . $exception->getMessage());

            return HttpException::internal($exception->getMessage(), $exception);
        }

        // Filet de sécurité. Le message d'une exception inattendue peut contenir
        // n'importe quoi — chemin absolu, extrait de requête, valeur de
        // configuration — et n'a rien à faire dans un navigateur.
        $this->logger->error(sprintf(
            '%s: %s (%s:%d)',
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine()
        ));

        return HttpException::internal($exception->getMessage(), $exception);
    }
}
