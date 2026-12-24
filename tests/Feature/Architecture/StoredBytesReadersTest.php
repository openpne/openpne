<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * An uploaded picture may carry where it was taken, so its stored bytes reach nobody but an administrator
 * (docs/internals/security.md, "Inline delivery is re-encoded"). A new reader of the storage is added to the list
 * once it is known to keep that; a controller sends a file through FileResponse, which decides by its type.
 */
class StoredBytesReadersTest extends TestCase
{
    public function test_the_stored_bytes_are_read_only_where_a_picture_is_drawn_again_or_an_administrator_asks(): void
    {
        $this->assertSame([
            'app/Files/CopiedUpload.php',
            'app/Files/DbBlobFileStorage.php',
            'app/Files/FileResponse.php',
            'app/Files/FileStorage.php',
            'app/Files/ImageCache.php',
            'app/Http/Controllers/Admin/AdminFileController.php',
        ], $this->filesContaining('/\breadStream\(/'));
    }

    /** @return list<string> */
    private function filesContaining(string $pattern): array
    {
        $found = [];
        foreach ((new Finder)->files()->in(app_path())->name('*.php')->contains($pattern) as $file) {
            $found[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
        }
        sort($found);

        return $found;
    }
}
