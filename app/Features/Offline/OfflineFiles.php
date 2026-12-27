<?php

declare(strict_types=1);

namespace App\Features\Offline;

/** The built files the pages a device keeps are drawn with (docs/internals/offline.md). */
final class OfflineFiles
{
    private const ENTRIES = ['resources/css/app.css', 'resources/js/app.tsx'];

    /** What a member reads. A form is not drawn without a connection, so its page is left out. */
    private const PAGES = '#^resources/js/pages/(community/(list|recent)|group/(show|photos|talk/index|topic/(show|recent|index)|event/(show|recent|index)|calendar/index)|diary/(show|feed|list)|timeline/(index|show)|notifications/index|message/conversations?/index|friend/list|member/show|home/issues?|dashboard|offline/missing)\\.tsx$#';

    /** @return list<string> empty while the site is run from the development server */
    public static function urls(): array
    {
        $path = public_path('build/manifest.json');
        if (! is_file($path) || is_file(public_path('hot'))) {
            return [];
        }
        $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $files = [];
        $seen = [];
        $wanted = [...self::ENTRIES, ...preg_grep(self::PAGES, array_keys($manifest)) ?: []];
        while (($name = array_pop($wanted)) !== null) {
            $chunk = $manifest[$name] ?? null;
            if ($chunk === null || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $files = [...$files, $chunk['file'], ...$chunk['css'] ?? []];
            $wanted = [...$wanted, ...$chunk['imports'] ?? []];
        }

        return array_map(fn (string $file): string => asset('build/'.$file), array_values(array_unique($files)));
    }
}
