<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Member;
use App\Support\ReadOnlySite;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use PDO;
use PDOException;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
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
        $schedule = $this->app->make(Schedule::class);
        $schedule->call(fn () => null)->name('of the site itself');
        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
        $passing = fn (): array => array_filter($schedule->events(), fn (Event $event): bool => $event->filtersPass($this->app));
        $this->assertCount(count($schedule->events()), $passing());
        $this->assertNotFalse(event(new Looping('database', 'default'), halt: true));

        Artisan::call('openpne:read-only', ['state' => 'on']);

        $this->assertSame([], $passing());
        $this->assertFalse(event(new Looping('database', 'default'), halt: true));
    }

    public function test_a_process_that_goes_on_running_sees_the_mark_go(): void
    {
        Artisan::call('openpne:read-only', ['state' => 'on']);
        $this->assertTrue(ReadOnlySite::declared());
        // Not unlink(), which would clear what PHP remembers of the file.
        Process::run(['rm', ReadOnlySite::file()])->throw();

        $this->assertFalse(ReadOnlySite::declared());
    }

    public function test_the_command_says_so_where_it_changed_nothing(): void
    {
        $this->artisan('openpne:read-only', ['state' => 'ON'])->expectsOutputToContain('on or off')->assertFailed();
        // A directory in its place cannot be written as a file.
        File::makeDirectory(ReadOnlySite::file());
        $this->artisan('openpne:read-only', ['state' => 'on'])->expectsOutputToContain('Nothing has changed')->assertFailed();
    }

    public function test_the_page_without_scripts_gives_the_reason_in_the_readers_language(): void
    {
        Artisan::call('openpne:read-only', ['state' => 'on']);

        $this->post('/login', [], ['Accept-Language' => 'en'])->assertStatus(503)->assertSee('Nothing can be written just now')->assertDontSee('Under maintenance');
        $this->post('/login', [], ['Accept-Language' => 'ja'])->assertStatus(503)->assertSee('今は書き込めません');
    }

    public function test_a_commit_that_failed_is_refused_too_and_the_log_names_the_error(): void
    {
        Log::shouldReceive('critical')->once()->withArgs(fn (string $message, array $context): bool => $context['exception'] instanceof PDOException);
        $commit = new PDOException('full');
        $commit->errorInfo = ['HY000', 13, 'database or disk is full'];
        Route::post('/commit-fails', fn () => throw $commit);

        $this->post('/commit-fails')->assertStatus(503)->assertHeader(ReadOnlySite::HEADER, '1');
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

    /** The database itself then holds rows that were never committed. */
    public function test_a_database_left_in_the_middle_of_a_write_is_not_read_as_unchanging(): void
    {
        if (posix_getuid() === 0) {
            $this->markTestSkipped('root writes to any directory.');
        }
        $path = $this->directory.'/site.sqlite';
        $database = new PDO('sqlite:'.$path);
        $database->exec('pragma cache_size = 2; pragma cache_spill = 2; create table things (body text); begin');
        $insert = $database->prepare('insert into things values (?)');
        for ($i = 0; $i < 200; $i++) {
            $insert->execute([str_repeat('x', 1000)]);
        }
        $database->exec('commit; begin; update things set body = \'never committed\'');
        File::makeDirectory($this->directory.'/cut');
        copy($path, $this->directory.'/cut/site.sqlite');
        copy($path.'-journal', $this->directory.'/cut/site.sqlite-journal');
        $database->exec('rollback');
        chmod($this->directory.'/cut/site.sqlite', 0444);
        chmod($this->directory.'/cut', 0555);
        config(['database.connections.closed' => ['driver' => 'sqlite', 'database' => $this->directory.'/cut/site.sqlite', 'prefix' => '']]);

        $this->inConsole(false);
        try {
            $this->expectException(PDOException::class);
            DB::connection('closed')->table('things')->where('body', 'never committed')->count();
        } finally {
            $this->inConsole(true);
            chmod($this->directory.'/cut', 0755);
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
