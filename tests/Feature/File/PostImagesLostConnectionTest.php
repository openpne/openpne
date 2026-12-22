<?php

declare(strict_types=1);

namespace Tests\Feature\File;

use App\Files\FileStorage;
use App\Files\ImageCache;
use App\Files\PostImages;
use App\Models\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;
use Throwable;

class PostImagesLostConnectionTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Only a server can drop the connection.');
        }

        $this->openSecondConnection();
        Storage::fake('image_cache');
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    #[TestWith(['a query'])]
    #[TestWith(['the commit'])]
    public function test_a_connection_lost_before_the_end_undoes_each_picture_once(string $noticedBy): void
    {
        $deletes = $this->countDeletes();
        $files = [];

        $thrown = $this->thrownBy(function () use (&$files, $noticedBy): void {
            $images = app(PostImages::class);
            $images->compensating(function (callable $store) use ($images, &$files, $noticedBy): void {
                $files[] = $store($this->image(), 'diary', 1);
                $files[] = $store($this->image(), 'diary', 1);
                // Another undo registered on the same connection, as an action nested in another has.
                $images->compensating(function (callable $store) use (&$files): void {
                    $files[] = $store($this->image(), 'diary', 1);
                });

                $this->killConnection();

                if ($noticedBy === 'a query') {
                    DB::table('members')->count();
                }
            });
        });

        $this->assertStringContainsString('gone away', $thrown->getMessage());
        $this->assertCount(3, $files);
        $this->assertSame(0, File::query()->whereKey(array_map(static fn (File $file): int => $file->getKey(), $files))->count());

        foreach ($files as $file) {
            $this->assertSame(1, $deletes[$file->getKey()] ?? 0);
            $this->assertFalse(app(ImageCache::class)->hasCanonical($file));
        }

        // The reconnected connection takes the next save.
        $kept = app(PostImages::class)->compensating(fn (callable $store): File => $store($this->image(), 'diary', 1));
        $this->assertSame(0, DB::transactionLevel());
        $this->assertTrue(File::whereKey($kept->getKey())->exists());
        $this->assertTrue(app(ImageCache::class)->hasCanonical($kept));
    }

    /** @return \ArrayObject<int, int> how often each file's bytes were asked to go, by file id; the rollback has already taken the rows */
    private function countDeletes(): \ArrayObject
    {
        $deletes = new \ArrayObject;
        $real = app(FileStorage::class);

        $this->partialMock($real::class, function (MockInterface $mock) use ($deletes, $real): void {
            $mock->shouldReceive('delete')->andReturnUsing(function (File $file) use ($deletes, $real): void {
                $deletes[$file->getKey()] = ($deletes[$file->getKey()] ?? 0) + 1;

                // Bounded, so that an undo which calls itself fails here and not by exhausting memory.
                if ($deletes[$file->getKey()] > 5) {
                    throw new RuntimeException('The undo calls itself.');
                }

                $real->delete($file);
            });
        });
        $this->app->instance(FileStorage::class, app($real::class));

        return $deletes;
    }

    private function killConnection(): void
    {
        $id = (int) DB::selectOne('select connection_id() as id')->id;
        DB::connection(self::SECOND)->statement("KILL {$id}");

        // KILL returns before the server has closed the connection.
        $this->assertTrue(retry(50, function () use ($id): bool {
            $open = DB::connection(self::SECOND)->table('information_schema.processlist')->where('id', $id)->exists();

            return $open ? throw new RuntimeException('Still open.') : true;
        }, 20));
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->image('a.png', 40, 20);
    }

    private function thrownBy(callable $work): Throwable
    {
        try {
            $work();
        } catch (Throwable $e) {
            return $e;
        }

        $this->fail('Nothing was thrown.');
    }
}
