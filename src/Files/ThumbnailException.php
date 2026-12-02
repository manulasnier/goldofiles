<?php

namespace Goldofiles\Files;

use RuntimeException;

/**
 * Aperçu impossible à produire.
 *
 * Ce n'est pas une erreur bloquante du point de vue de l'utilisateur : le
 * fichier existe et reste utilisable, seule sa vignette manque. Le point
 * d'entrée HTTP répond par un pictogramme de repli plutôt que par une erreur.
 */
final class ThumbnailException extends RuntimeException
{
}
