<?php

namespace Goldofiles\Http;

use RuntimeException;

/**
 * Erreur portant à la fois un code HTTP et un message affichable.
 *
 * Le point important est la séparation des deux publics :
 *
 * - `$feedback` part au navigateur et sera lu par un humain. Il est en
 *   français, sans détail technique.
 * - `getMessage()` part au journal. Il peut contenir un chemin, un nom de
 *   classe, tout ce qui aide au diagnostic.
 *
 * Confondre les deux est la façon habituelle de transformer un message
 * d'erreur en fuite d'information — chemins du serveur affichés à l'écran,
 * requête SQL dans une alerte. Ici la séparation est portée par le type, on ne
 * peut pas se tromper par inadvertance.
 */
final class HttpException extends RuntimeException
{
    public function __construct(
        private readonly int $status,
        private readonly Feedback $feedback,
        string $logMessage = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($logMessage !== '' ? $logMessage : $feedback->message, 0, $previous);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function feedback(): Feedback
    {
        return $this->feedback;
    }

    /**
     * Requête malformée ou entrée non conforme.
     */
    public static function badRequest(string $message, string $logMessage = ''): self
    {
        return new self(400, Feedback::error($message), $logMessage);
    }

    /**
     * Utilisateur non authentifié ou action non autorisée.
     */
    public static function forbidden(string $message, string $logMessage = ''): self
    {
        return new self(403, Feedback::error($message), $logMessage);
    }

    public static function notFound(string $message, string $logMessage = ''): self
    {
        return new self(404, Feedback::error($message), $logMessage);
    }

    /**
     * Conflit d'état : destination déjà occupée, doublon refusé.
     */
    public static function conflict(string $message, string $logMessage = ''): self
    {
        return new self(409, Feedback::error($message), $logMessage);
    }

    /**
     * Erreur interne — le message affiché reste volontairement générique.
     */
    public static function internal(string $logMessage = '', ?\Throwable $previous = null): self
    {
        return new self(
            500,
            Feedback::error('Une erreur est survenue. Si elle persiste, prévenez votre prestataire.'),
            $logMessage,
            $previous
        );
    }
}
