<?php

namespace Goldofiles;

/**
 * Version du composant.
 *
 * Source unique de vérité : le CHANGELOG.md et le README référencent cette
 * constante, jamais un numéro recopié à la main.
 */
final class Version
{
    /** Version courante, format SemVer. */
    public const NUMBER = '1.0.0';

    /** Nom affiché dans l'interface et les en-têtes. */
    public const NAME = 'Goldofiles';

    /**
     * Nom et numéro réunis, par exemple « Goldofiles 1.0.0 ».
     */
    public static function full(): string
    {
        return self::NAME . ' ' . self::NUMBER;
    }
}
