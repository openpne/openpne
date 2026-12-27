<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Member;
use App\Support\ReadOnlySite;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class ReadOnlySiteTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        // The tests that run beside this one share the usual one.
        $this->directory = sys_get_temp_dir().'/openpne-read-only-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->directory.'/framework/views', recursive: true);
        $this->app->useStoragePath($this->directory);
    }

    protected function tearDown(): void
    {
        @chmod($this->directory, 0755);
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_a_declared_site_is_read_and_refuses_a_post_with_the_reason(): void
    {
        $member = Member::factory()->create();
        Artisan::call('openpne:read-only', ['state' => 'on']);

        $this->actingAs($member)->get('/timeline')->assertOk();
        $this->actingAs($member)->post('/timeline/create', ['body' => 'x'])->assertStatus(503)->assertHeader(ReadOnlySite::HEADER, '1');

        Artisan::call('openpne:read-only', ['state' => 'off']);
        $this->assertNotSame(503, $this->actingAs($member)->post('/timeline/create', ['body' => 'x'])->getStatusCode());
    }

    public function test_a_declared_site_has_the_database_itself_refuse_a_write(): void
    {
        $config = config('database.connections.'.config('database.default'));
        if ($config['driver'] === 'sqlite') {
            $config['database'] = $this->directory.'/site.sqlite';
            (new PDO('sqlite:'.$config['database']))->exec('create table cache (key text, value text, expiration integer)');
        }
        config(['database.connections.guarded' => $config]);

        Artisan::call('openpne:read-only', ['state' => 'on']);
        $this->inConsole(false);

        $this->assertSame(0, DB::connection('guarded')->table('cache')->where('key', 'none')->count());
        try {
            DB::connection('guarded')->table('cache')->insert(['key' => 'x', 'value' => 'x', 'expiration' => 1]);
            $this->fail('It was written.');
        } catch (QueryException $e) {
            $this->assertTrue(ReadOnlySite::caused($e), $e->getMessage());
        } finally {
            $this->inConsole(true);
            DB::purge('guarded');
        }
    }

    public function test_a_page_goes_without_the_writes_beside_it_and_a_post_does_not_pass_a_limit_uncounted(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite can be made read-only inside the transaction of the test.');
        }
        config(['session.driver' => 'database', 'cache.default' => 'database']);
        $member = Member::factory()->create();
        DB::statement('pragma query_only = 1');
        $this->inConsole(false);

        try {
            $page = $this->actingAs($member)->get('/timeline');
            $post = $this->actingAs($member)->post('/timeline/create', ['body' => 'x']);
            $this->app['auth']->forgetGuards();
            $login = $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'x']);
        } finally {
            $this->inConsole(true);
            DB::statement('pragma query_only = 0');
        }

        $page->assertOk();
        $post->assertStatus(503)->assertHeader(ReadOnlySite::HEADER, '1');
        $login->assertStatus(503)->assertHeader(ReadOnlySite::HEADER, '1');
    }

    /** What they wrote after the copy was taken would be lost, and a mail sent twice. */
    public function test_the_scheduler_and_the_queue_worker_wait_while_it_is_declared(): void
    {
        $events = $this->app->make(Schedule::class)->events();
        $this->assertNotSame([], $events);
        $passing = fn (): array => array_filter($events, fn (Event $event): bool => $event->filtersPass($this->app));
        $this->assertCount(count($events), $passing());
        $this->assertNotFalse(event(new Looping('database', 'default'), halt: true));

        Artisan::call('openpne:read-only', ['state' => 'on']);

        $this->assertSame([], $passing());
        $this->assertFalse(event(new Looping('database', 'default'), halt: true));
    }

    public function test_a_wal_database_in_a_directory_that_takes_no_file_is_still_read(): void
    {
        if (posix_getuid() === 0) {
            $this->markTestSkipped('root writes to any directory.');
        }
        $path = $this->directory.'/a b?#%.sqlite';
        $database = new PDO('sqlite:'.$path);
        $database->exec('pragma journal_mode = wal; create table things (id integer); insert into things values (7)');
        unset($database);
        chmod($path, 0444);
        chmod($this->directory, 0555);
        config(['database.connections.closed' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '']]);

        $this->inConsole(false);
        try {
            $this->assertSame(7, (int) DB::connection('closed')->table('things')->value('id'));
        } finally {
            $this->inConsole(true);
            DB::purge('closed');
        }
    }

    public function test_only_a_database_that_takes_no_write_counts(): void
    {
        $this->assertTrue(ReadOnlySite::caused($this->failure(8)));
        $this->assertTrue(ReadOnlySite::caused($this->failure(13)));
        $this->assertFalse(ReadOnlySite::caused($this->failure(5)));
        $this->assertFalse(ReadOnlySite::caused($this->failure(19)));
        $this->assertFalse(ReadOnlySite::caused(new RuntimeException));
    }

    private function inConsole(bool $is): void
    {
        (fn () => $this->isRunningInConsole = $is)->call($this->app);
    }

    private function failure(int $code): QueryException
    {
        $e = new PDOException('no');
        $e->errorInfo = ['HY000', $code, 'no'];

        return new QueryException('sqlite', 'update x', [], $e);
    }
}
