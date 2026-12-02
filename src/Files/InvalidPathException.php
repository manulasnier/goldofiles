<?php

namespace Goldofiles\Files;

use InvalidArgumentException;

/**
 * Chemin refusé par PathResolver.
 *
 * Signale une entrée navigateur hors contrat (remontée « ../ », octet nul,
 * segment non normalisé). Cette exception traduit une tentative, pas un
 * incident technique : elle mérite une entrée de journal, et côté navigateur
 * un message générique sans détail sur le chemin refusé.
 */
final class InvalidPathException extends InvalidArgumentException
{
}
