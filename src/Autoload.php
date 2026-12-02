<?php

/**
 * Autoloader interne du composant.
 *
 * Goldofiles s'installe en « drop-in » : on copie le dossier dans le projet hôte
 * et rien d'autre. Il ne peut donc pas compter sur l'autoload Composer du
 * projet, qui n'existe pas forcément (ou qui ne déclare aucun PSR-4).
 *
 * Cet autoloader ne gère que le namespace Goldofiles\ et ne touche pas aux autres,
 * il cohabite donc sans risque avec un autoload Composer déjà enregistré.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Goldofiles\\';
    $length = strlen($prefix);

    if (strncmp($class, $prefix, $length) !== 0) {
        return;
    }

    $relative = substr($class, $length);
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require $file;
    }
});
