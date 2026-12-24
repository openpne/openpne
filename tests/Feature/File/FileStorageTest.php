<?php

namespace Tests\Feature\File;

use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Models\File;
use App\Providers\FilesServiceProvider;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MemoryFileStorage;
use Tests\TestCase;
use Throwable;

class FileStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_blob_roundtrip_preserves_every_byte_value(): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();
        // 1 KiB spanning all 256 byte values, so NUL and 0xFF are present — an
        // ASCII-only fixture would hide text-binding / encoding corruption.
        $bytes = $this->binaryFixture(1024);

        $storage->writeStream($file, $this->streamOf($bytes));

        $this->assertSame($bytes, $this->readAll($storage, $file));
    }

    public function test_blob_roundtrip_above_64kib_proves_longblob(): void
    {
        // MySQL BLOB caps at 64 KiB; this would truncate unless the column is
        // LONGBLOB (SQLite BLOB is unbounded, so it passes trivially there).
        $storage = app(FileStorage::class);
        $file = File::factory()->create();
        $bytes = $this->binaryFixture(100 * 1024);

        $storage->writeStream($file, $this->streamOf($bytes));

        $this->assertSame($bytes, $this->readAll($storage, $file));
    }

    public function test_blob_roundtrip_multi_megabyte(): void
    {
        // A few MB stays well under the default max_allowed_packet; a regression
        // that tightened it would surface here rather than in production uploads.
        $storage = app(FileStorage::class);
        $file = File::factory()->create();
        $bytes = $this->binaryFixture(3 * 1024 * 1024);

        $storage->writeStream($file, $this->streamOf($bytes));

        $this->assertSame($bytes, $this->readAll($storage, $file));
    }

    #[DataProvider('partBoundaries')]
    public function test_a_blob_is_read_in_parts_that_join_without_a_gap(int $size): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();
        // Random, so a part read from the wrong place shows, as it would not in a repeating fixture.
        $bytes = $size === 0 ? '' : random_bytes($size);
        $storage->writeStream($file, $this->streamOf($bytes));

        $this->assertTrue($bytes === $this->readAll($storage, $file));
    }

    /** @return array<string, array{int}> */
    public static function partBoundaries(): array
    {
        $part = 1024 * 1024;

        return ['empty' => [0], 'a byte under one part' => [$part - 1], 'one part' => [$part], 'a byte over it' => [$part + 1], 'parts larger than the first' => [18 * $part + 7]];
    }

    public function test_reading_a_large_blob_does_not_hold_it_in_memory(): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();
        $storage->writeStream($file, $this->streamOf(random_bytes(12 * 1024 * 1024)));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $stream = $storage->readStream($file);
        $held = memory_get_peak_usage() - $before;
        fclose($stream);

        $this->assertLessThan(7 * 1024 * 1024, $held);
    }

    public function test_a_row_deleted_between_two_parts_is_an_error_and_not_a_shorter_file(): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();
        $storage->writeStream($file, $this->streamOf($this->binaryFixture(3 * 1024 * 1024)));
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use ($file, &$reads): void {
            if (str_contains($query->sql, 'substr(bin') && ++$reads === 1) {
                DB::table('file_bin')->where('file_id', $file->id)->delete();
            }
        });

        $this->assertThrows(fn () => $storage->readStream($file), RuntimeException::class, 'Unable to read all the stored bytes');
    }

    public function test_a_null_blob_from_openpne3_reads_as_empty(): void
    {
        $file = File::factory()->create();
        DB::table('file_bin')->insert(['file_id' => $file->id, 'bin' => null, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('', $this->readAll(app(FileStorage::class), $file));
    }

    public function test_blob_write_overwrites_existing_bytes(): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();

        $storage->writeStream($file, $this->streamOf('first'));
        $storage->writeStream($file, $this->streamOf('second'));

        $this->assertSame('second', $this->readAll($storage, $file));
    }

    public function test_blob_exists_reflects_presence(): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();

        $this->assertFalse($storage->exists($file));
        $storage->writeStream($file, $this->streamOf('x'));
        $this->assertTrue($storage->exists($file));
        $storage->delete($file);
        $this->assertFalse($storage->exists($file));
    }

    public function test_blob_delete_is_idempotent(): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();

        // No bytes were ever written; deleting must be a no-op, not an error,
        // because the deleting observer runs before the file_bin FK cascade.
        $storage->delete($file);

        $this->assertFalse($storage->exists($file));
    }

    public function test_blob_read_missing_throws(): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();

        $this->expectException(RuntimeException::class);
        $storage->readStream($file);
    }

    public function test_uploader_persists_metadata_and_bytes(): void
    {
        $bytes = $this->binaryFixture(2048);
        $upload = UploadedFile::fake()->createWithContent('avatar.bin', $bytes);

        $file = app(FileUploader::class)->store($upload, 'community_image', 7);

        $this->assertTrue($file->exists);
        $this->assertSame('community_image', $file->related_entity_type);
        $this->assertSame(7, $file->related_entity_id);
        $this->assertSame(strlen($bytes), $file->byte_size);
        // byte_size must equal the stored content length (verification invariant).
        $this->assertSame($file->byte_size, strlen($this->readAll(app(FileStorage::class), $file)));
        $this->assertTrue(app(FileStorage::class)->exists($file));
    }

    public function test_deleting_file_row_removes_its_bytes(): void
    {
        $storage = app(FileStorage::class);
        $file = File::factory()->create();
        $storage->writeStream($file, $this->streamOf('payload'));
        $this->assertTrue($storage->exists($file));

        // The FileObserver removes the bytes; for DB-BLOB the FK cascade would too.
        $file->delete();

        $this->assertSame(0, DB::table('file_bin')->where('file_id', $file->id)->count());
    }

    public function test_name_collision_on_save_does_not_remove_the_existing_files_bytes(): void
    {
        // The collision is forced by pinning the random token; the store keys bytes by name, as a backend outside the database would.
        $this->instance(FileStorage::class, $store = new MemoryFileStorage);
        Str::createRandomStringsUsing(fn (int $length): string => str_repeat('a', $length));

        try {
            $existing = app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('a.bin', 'KEEP'));
            $this->assertTrue($store->exists($existing));

            try {
                app(FileUploader::class)->store(UploadedFile::fake()->createWithContent('b.bin', 'OTHER'));
                $this->fail('expected a name unique-constraint violation on the second upload');
            } catch (Throwable) {
                // expected: the second upload collides on files.name
            }

            // The pre-existing file's bytes must be untouched by the failed upload.
            $this->assertTrue($store->exists($existing));
            $this->assertSame('KEEP', $this->readAll(app(FileStorage::class), $existing));
        } finally {
            Str::createRandomStringsNormally();
        }
    }

    public function test_a_files_disk_other_than_blob_fails_the_boot(): void
    {
        // Empty named the default filesystem disk, not the database.
        foreach (['local', 's3', ''] as $disk) {
            config(['openpne.files.legacy_disk' => $disk]);

            try {
                (new FilesServiceProvider($this->app))->register();
                $this->fail("Expected OPENPNE_FILES_DISK={$disk} to be rejected.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString("OPENPNE_FILES_DISK [{$disk}]", $e->getMessage());
            }
        }

        foreach ([null, 'blob'] as $disk) {
            config(['openpne.files.legacy_disk' => $disk]);
            (new FilesServiceProvider($this->app))->register();
        }
    }

    public function test_a_disk_left_in_an_earlier_releases_cached_config_fails_the_boot(): void
    {
        config(['openpne.files.legacy_disk' => null, 'openpne.files.disk' => 'local']);

        try {
            (new FilesServiceProvider($this->app))->register();
            $this->fail('Expected a cached openpne.files.disk=local to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('OPENPNE_FILES_DISK [local]', $e->getMessage());
        }

        config(['openpne.files.disk' => 'blob']);
        (new FilesServiceProvider($this->app))->register();
    }

    private function readAll(FileStorage $storage, File $file): string
    {
        $stream = $storage->readStream($file);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return $contents;
    }

    /**
     * @return resource
     */
    private function streamOf(string $bytes)
    {
        $stream = fopen('php://temp', 'r+b');
        assert($stream !== false);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    private function binaryFixture(int $size): string
    {
        $alphabet = implode('', array_map('chr', range(0, 255)));

        return substr(str_repeat($alphabet, (int) ceil($size / 256)), 0, $size);
    }
}
