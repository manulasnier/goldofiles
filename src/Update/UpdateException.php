<?php

namespace Goldofiles\Update;

use RuntimeException;

/**
 * Échec de la mise à jour du composant.
 *
 * Porte deux messages, comme HttpException : `userMessage` est affiché tel
 * quel et dit à la personne quoi faire ; `getMessage()` part au journal et
 * peut contenir un chemin ou une réponse de GitHub.
 */
final class UpdateException extends RuntimeException
{
    public function __construct(
        public readonly string $userMessage,
        string $logMessage = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($logMessage !== '' ? $logMessage : $userMessage, 0, $previous);
    }
}
