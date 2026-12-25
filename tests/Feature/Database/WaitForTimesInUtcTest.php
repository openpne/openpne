<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Database\StoredTime;
use App\Database\TimesToUtc;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Files of this version over a database whose times are still on the site's clock: a request would
 * write in UTC what `migrate` then moves once more.
 */
class WaitForTimesInUtcTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        // The file that remembers the move is this test's own, not the one the other tests share.
        $this->storage = sys_get_temp_dir().'/openpne-times-'.bin2hex(random_bytes(6));
        mkdir($this->storage.'/framework', 0700, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        StoredTime::inZone(null);
        new Filesystem()->deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_a_request_waits_until_the_times_have_moved(): void
    {
        $this->beforeTheMove();

        $this->get('/login')->assertServiceUnavailable()->assertHeader('Retry-After', '60');
        $this->post('/login', ['email' => 'a@example.com', 'password' => 'x'])->assertServiceUnavailable();
        $this->assertFileDoesNotExist($this->storage.'/framework/times-in-utc');

        $this->afterTheMove();

        $this->get('/login')->assertOk();
    }

    public function test_the_database_is_asked_only_until_the_move_was_seen(): void
    {
        $this->get('/login')->assertOk();
        $this->assertFileExists($this->storage.'/framework/times-in-utc');

        DB::enableQueryLog();
        $this->get('/login')->assertOk();
        $this->assertSame([], array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'migrations')));
    }

    public function test_migrating_a_database_from_before_the_move_forgets_that_it_was_seen(): void
    {
        $this->get('/login')->assertOk();
        $this->beforeTheMove();

        TimesToUtc::whenMigrating(new MigrationsStarted('up'));

        $this->get('/login')->assertServiceUnavailable();
    }

    public function test_a_database_that_was_never_migrated_is_let_through(): void
    {
        DB::statement('ALTER TABLE migrations RENAME TO migrations_away');
        try {
            $this->assertTrue(TimesToUtc::seenMoved());
        } finally {
            DB::statement('ALTER TABLE migrations_away RENAME TO migrations');
        }
    }

    private function beforeTheMove(): void
    {
        DB::table('migrations')->where('migration', TimesToUtc::MIGRATION)->delete();
    }

    private function afterTheMove(): void
    {
        DB::table('migrations')->insert(['migration' => TimesToUtc::MIGRATION, 'batch' => 99]);
    }
}
