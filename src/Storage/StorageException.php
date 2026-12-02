<?php

namespace Goldofiles\Storage;

use RuntimeException;

/**
 * Erreur de la couche de stockage.
 *
 * Les messages de cette exception peuvent contenir des chemins physiques :
 * ils sont destinés aux journaux, jamais à l'utilisateur. La couche HTTP
 * traduit toujours l'erreur en message générique côté navigateur.
 */
class StorageException extends RuntimeException
{
}
