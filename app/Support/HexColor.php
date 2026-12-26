<?php

declare(strict_types=1);

namespace App\Support;

/** Arithmetic on `#rrggbb` colors, with the contrast of WCAG 2. */
final class HexColor
{
    public static function isValid(string $hex): bool
    {
        return preg_match('/\A#[0-9a-fA-F]{6}\z/', $hex) === 1;
    }

    public static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(
            static fn (int $channel): float => $channel / 255 <= 0.03928 ? $channel / 255 / 12.92 : (($channel / 255 + 0.055) / 1.055) ** 2.4,
            self::channels($hex),
        );

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    public static function contrast(string $one, string $other): float
    {
        $a = self::luminance($one);
        $b = self::luminance($other);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /** @param float $part how much of $other, from 0 to 1 */
    public static function mix(string $hex, string $other, float $part): string
    {
        return vsprintf('#%02x%02x%02x', array_map(
            static fn (int $a, int $b): int => (int) round($a + ($b - $a) * $part),
            self::channels($hex), self::channels($other),
        ));
    }

    /**
     * $hex, or as near to it on the way to $toward as reaches $ratio on every one of $grounds.
     *
     * @param  list<string>  $grounds
     */
    public static function readable(string $hex, string $toward, array $grounds, float $ratio): string
    {
        for ($step = 0; $step < 20; $step++) {
            $mixed = self::mix($hex, $toward, $step / 20);
            if (min(array_map(static fn (string $ground): float => self::contrast($mixed, $ground), $grounds)) >= $ratio) {
                return $mixed;
            }
        }

        return $toward;
    }

    /** @return array{int, int, int} */
    private static function channels(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }
}
