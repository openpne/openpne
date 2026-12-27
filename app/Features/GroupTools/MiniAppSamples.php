<?php

declare(strict_types=1);

namespace App\Features\GroupTools;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** The mini apps that come with the software, to be placed as they are and changed later: resources/mini-apps, a folder for each language. */
final class MiniAppSamples
{
    /** @return list<array{key: string, name: string, summary: string}> none in a language that has no folder */
    public static function list(): array
    {
        return array_map(static fn (array $one): array => ['key' => $one['key'], 'name' => $one['name'], 'summary' => $one['summary']], self::read(app()->getLocale()));
    }

    /**
     * @return array{key: string, name: string, summary: string, format?: string, wishes: list<string>, records: list<array<string, mixed>>, people: list<string>, html: string}|null
     */
    public static function find(string $key): ?array
    {
        $locale = app()->getLocale();
        $found = array_find(self::read($locale), static fn (array $one): bool => $one['key'] === $key);

        return $found === null ? null : [...$found, 'people' => self::file($locale)['people'], 'html' => self::html($locale, $key)];
    }

    /** What an AI has to know to write records the sample can show, for those an AI has a part in. */
    public static function format(?string $key): ?string
    {
        foreach (self::locales() as $locale) {
            $found = array_find(self::read($locale), static fn (array $one): bool => $one['key'] === $key);
            if (isset($found['format'])) {
                return $found['format'];
            }
        }

        return null;
    }

    /** Whether it is word for word what ships, in any language: nobody but the software's makers has put anything in it. */
    public static function ships(?string $key, string $html): bool
    {
        if ($key === null) {
            return false;
        }

        return array_any(self::locales(), static fn (string $locale): bool => array_any(self::read($locale), static fn (array $one): bool => $one['key'] === $key) && self::html($locale, $key) === Str::trim($html));
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn (string $locale): array => array_column(self::read($locale), 'key'), self::locales()))));
    }

    /** @return list<string> */
    public static function locales(): array
    {
        return array_values(array_map(basename(...), File::directories(resource_path('mini-apps'))));
    }

    private static function html(string $locale, string $key): string
    {
        return Str::trim(File::get(resource_path("mini-apps/{$locale}/{$key}.html")));
    }

    /** @return list<array{key: string, name: string, summary: string, format?: string, wishes: list<string>, records: list<array<string, mixed>>}> */
    private static function read(string $locale): array
    {
        return in_array($locale, self::locales(), true) ? self::file($locale)['samples'] : [];
    }

    /** @return array<string, mixed> */
    private static function file(string $locale): array
    {
        return File::json(resource_path("mini-apps/{$locale}/samples.json"), JSON_THROW_ON_ERROR);
    }
}
