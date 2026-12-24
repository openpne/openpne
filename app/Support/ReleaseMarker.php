<?php

declare(strict_types=1);

namespace App\Support;

/** See docs/internals/runtime.md, "Release marker". */
final class ReleaseMarker
{
    public const FILE = 'RELEASE';

    public static function sha(): ?string
    {
        return self::value('sha');
    }

    public static function version(): ?string
    {
        return self::value('version');
    }

    private static function value(string $key): ?string
    {
        $path = base_path(self::FILE);

        if (! is_file($path)) {
            return null;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_starts_with($line, $key.'=')) {
                $value = trim(substr($line, strlen($key) + 1));

                return $value === '' ? null : $value;
            }
        }

        return null;
    }
}
