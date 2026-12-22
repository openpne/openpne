<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A browser and a system for a person to recognise a device by. What a user agent claims and no more:
 * an iPad on its default setting calls itself a Mac.
 */
final class UserAgentLabel
{
    /** Tried in order, since most browsers also name the ones they are built on or imitate. */
    private const BROWSERS = [
        'Edge' => '/\bEdg(?:e|A|iOS)?\//',
        'Opera' => '/\b(?:OPR|OPT|OPiOS)\//',
        'Samsung Internet' => '/\bSamsungBrowser\//',
        'LINE' => '/\bLine\//',
        'Firefox' => '/\b(?:Firefox|FxiOS)\//',
        'Chrome' => '/\b(?:Chrome|CriOS)\//',
        'Safari' => '/\bVersion\/.*\bSafari\//',
    ];

    private const SYSTEMS = [
        'iPhone' => '/\b(?:iPhone|iPod)\b/',
        'iPad' => '/\biPad\b/',
        'Android' => '/\bAndroid\b/',
        'ChromeOS' => '/\bCrOS\b/',
        'Windows' => '/\bWindows\b/',
        'Mac' => '/\bMacintosh\b/',
        'Linux' => '/\bLinux\b/',
    ];

    /** Null when it names nothing known. */
    public static function for(?string $userAgent): ?string
    {
        $browser = self::first(self::BROWSERS, (string) $userAgent);
        $system = self::first(self::SYSTEMS, (string) $userAgent);

        return $browser !== null && $system !== null ? "{$browser} ({$system})" : $browser ?? $system;
    }

    /** @param  array<string, string>  $patterns */
    private static function first(array $patterns, string $userAgent): ?string
    {
        return array_find_key($patterns, fn (string $pattern): bool => preg_match($pattern, $userAgent) === 1);
    }
}
