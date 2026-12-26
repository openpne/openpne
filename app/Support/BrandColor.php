<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The foreground is pure white or pure black, never an off-black: a mid-tone fill such as #0088aa
 * clears 4.5:1 against neither white nor slate-900, while pure black and white keep the worst case at
 * 4.58:1. resources/js/lib/identity-mark.ts must make the same choice.
 */
class BrandColor
{
    /** The built-in color used wherever no brand color is set (browser chrome, the Modern brand mark). */
    public const DEFAULT = '#2563eb';

    public const FOREGROUND_ON_DARK = '#ffffff';

    public const FOREGROUND_ON_LIGHT = '#000000';

    public static function isValid(string $hex): bool
    {
        return HexColor::isValid($hex);
    }

    /**
     * A WCAG contrast-ratio comparison rather than a luminance threshold, so a mid-gray fill stays
     * readable; invalid input falls back to white, as the client twin does.
     */
    public static function readableForeground(string $hex): string
    {
        if (! self::isValid($hex)) {
            return self::FOREGROUND_ON_DARK;
        }

        return HexColor::contrast(self::FOREGROUND_ON_LIGHT, $hex) >= HexColor::contrast(self::FOREGROUND_ON_DARK, $hex)
            ? self::FOREGROUND_ON_LIGHT
            : self::FOREGROUND_ON_DARK;
    }
}
