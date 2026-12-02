<?php

namespace Goldofiles\Security;

use RuntimeException;

/**
 * Dépôt refusé pour non-conformité.
 *
 * Contrairement à UnsafeFileException, le message est destiné à être affiché
 * tel quel à l'utilisateur : il doit rester en français, compréhensible, et ne
 * contenir aucun chemin ni détail d'implémentation.
 */
final class ValidationException extends RuntimeException
{
}
