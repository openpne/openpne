<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * An uploaded picture may carry where it was taken, so its stored bytes reach nobody but an administrator
 * (docs/internals/security.md, "Inline delivery is re-encoded"). A new reader of the storage is added to the list
 * once it is known to keep that.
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

    public function test_every_controller_that_sends_a_file_as_stored_asks_first_whether_it_is_a_picture(): void
    {
        $senders = $this->filesContaining('/->attachment\(\$request/');
        $this->assertContains('app/Http/Controllers/FileController.php', $senders);

        foreach ($senders as $file) {
            $this->assertMatchesRegularExpression(
                '/FileResponse::isRaster\(\$\w+\)\s*\?\s*\$\w+->inline\([^)]*\)\s*:\s*\$\w+->attachment\(/',
                (string) file_get_contents(base_path($file)),
                "{$file} can send a picture as it was uploaded",
            );
        }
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
