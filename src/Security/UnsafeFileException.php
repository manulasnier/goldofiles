<?php

namespace Goldofiles\Security;

use RuntimeException;

/**
 * Fichier refusé par un contrôle de sécurité.
 *
 * Distincte de ValidationException : celle-ci signale un contenu jugé
 * dangereux, là où l'autre signale une entrée simplement non conforme (trop
 * lourde, extension non autorisée). La distinction compte pour la
 * journalisation — un refus de sécurité mérite une trace, pas un dépôt trop
 * volumineux.
 */
final class UnsafeFileException extends RuntimeException
{
}
