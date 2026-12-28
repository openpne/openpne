<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Console\Commands\CheckCommand;
use App\Database\DatabaseServer;
use App\Models\Member;
use App\SiteCheck\BackupTools;
use App\SiteCheck\BeforeInstallCheck;
use App\SiteCheck\DatabaseHealth;
use App\SiteCheck\FetchedPage;
use App\SiteCheck\PhpCommand;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\SiteLayout;
use App\SiteCheck\SqliteSupport;
use App\SiteCheck\WebCheck;
use App\Support\Feature;
use App\Support\SchedulerMark;
use App\Support\SnsSettingKey;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\LockableFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Concerns\FakesDatabaseServer;
use Tests\TestCase;

class CheckCommandTest extends TestCase
{
    use FakesDatabaseServer;
    use RefreshDatabase;

    private const URL = 'https://sns.example.com';

    private const PARENT_URL = 'https://account.example.net/holder';

    private string $root;

    private SiteLayout $layout;

    private string|false $path;

    private string $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/openpne-check-test-'.bin2hex(random_bytes(4));
        $base = $this->root.'/site';
        foreach (['public', 'bootstrap/cache', 'storage/app/private', 'storage/app/public', 'storage/framework/cache/data',
            'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'tools'] as $directory) {
            mkdir($base.'/'.$directory, 0o755, true);
        }
        $this->layout = new SiteLayout($base, $base.'/public', $base.'/storage', $base.'/bootstrap/cache', $base.'/.env');
        $this->app->instance(SiteLayout::class, $this->layout);

        $this->connection = (string) config('database.default');
        $this->path = getenv('PATH');
        mkdir($base.'/public/build');
        file_put_contents($base.'/public/build/manifest.json', '{}');
        $this->tool('mysqldump');
        symlink(PHP_BINARY, $base.'/tools/php');
        putenv('PATH='.$base.'/tools');

        // The file driver's mark is in storage/, which tests in other processes share.
        $this->maintenance(false);

        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => self::URL,
            // Not SMTP, whose server the check signs in to.
            'mail.default' => 'sendmail',
            'trustedproxy.proxies' => [],
        ]);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        (new Filesystem)->deleteDirectory($this->root);
        // RefreshDatabase rolls back the default connection, which the MySQL tests point elsewhere.
        config(['database.default' => $this->connection]);

        parent::tearDown();
    }

    // Before installing

    public function test_before_runs_without_env_and_passes_on_a_host_that_has_what_a_site_needs(): void
    {
        $this->artisan('openpne:check', ['--lang' => 'en'])
            ->expectsOutputToContain('PHP on the command line: '.PHP_VERSION)
            ->expectsOutputToContain('There is no '.$this->layout->envFile.' yet')
            ->doesntExpectOutputToContain('[FAIL]')
            ->assertSuccessful();
    }

    public function test_the_extension_list_is_the_one_the_install_guide_names(): void
    {
        $guide = (string) file_get_contents(base_path('docs/installing.md'));
        $this->assertSame(1, preg_match('/with the extensions (.+?), and\s+`pdo_sqlite`/s', $guide, $match));
        preg_match_all('/`([a-z_]+)`/', $match[1], $names);

        $this->assertSame($names[1], BeforeInstallCheck::EXTENSIONS);
    }

    public function test_a_directory_that_cannot_be_written_fails_and_the_parent_counts_only_before_install(): void
    {
        $this->skipUnlessModeBitsBind();
        chmod($this->layout->storage.'/logs', 0o555);
        chmod($this->layout->parent(), 0o555);

        try {
            $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
                ->expectsOutputToContain('These cannot be written to: storage/logs, '.$this->layout->parent().'.')
                ->assertFailed();

            $this->installEnv();
            $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
                ->expectsOutputToContain('These cannot be written to: storage/logs.')
                ->assertFailed();
        } finally {
            chmod($this->layout->parent(), 0o755);
        }
    }

    public function test_backup_tools_are_found_on_path_without_being_run(): void
    {
        $tools = $this->layout->base.'/tools';
        unlink($tools.'/mysqldump');
        $this->tool('mariadb-dump');

        $this->assertSame($tools.'/mariadb-dump', BackupTools::mysql());
        $this->tool('mysqldump');
        $this->assertSame($tools.'/mysqldump', BackupTools::mysql());
        $this->assertFileDoesNotExist($tools.'/ran');

        unlink($tools.'/mysqldump');
        unlink($tools.'/mariadb-dump');
        // Not executable is not found.
        file_put_contents($tools.'/mysqldump', '');
        $this->assertNull(BackupTools::mysql());
    }

    public function test_a_host_with_no_backup_tool_fails_before_install(): void
    {
        $this->sqliteLibrary('3.26.0', extension: false);
        unlink($this->layout->base.'/tools/mysqldump');

        $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
            ->expectsOutputToContain('No database can be chosen for a new site here: SQLite needs pdo_sqlite on SQLite 3.26.0 or later, and PHP\'s sqlite3 extension; MySQL and MariaDB need')
            ->assertFailed();
    }

    /** @return array<string, array{?string, bool, string, list<string>}> */
    public static function sqliteVersions(): array
    {
        return [
            'the library setup takes, and the extension' => ['3.26.0', true, 'Databases: SQLite (backed up through PHP\'s sqlite3 extension), MySQL or MariaDB', []],
            'the library too old' => ['3.25.3', true, 'Databases: MySQL or MariaDB only', [
                'SQLite cannot be used here: pdo_sqlite on the command line runs on SQLite 3.25.3, and OpenPNE needs 3.26.0 or later.',
            ]],
            'no sqlite3 extension' => ['3.26.0', false, 'Databases: MySQL or MariaDB only', [
                'SQLite cannot be used here: PHP on the command line has no sqlite3 extension, which the backup uses.',
            ]],
            'no pdo_sqlite beside the extension' => [null, true, 'Databases: MySQL or MariaDB only', [
                'SQLite cannot be used here: PHP on the command line has no pdo_sqlite.',
            ]],
        ];
    }

    /** @param list<string> $lacks */
    #[DataProvider('sqliteVersions')]
    public function test_sqlite_passes_only_at_the_versions_setup_takes_and_each_thing_it_lacks_is_named(?string $library, bool $extension, string $databases, array $lacks): void
    {
        $this->sqliteLibrary($library, $extension);

        $check = $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])->expectsOutputToContain($databases);
        foreach ($lacks as $line) {
            $check->expectsOutputToContain($line);
        }
        if ($lacks === []) {
            $check->doesntExpectOutputToContain('SQLite cannot be used here');
        }
        $check->expectsOutputToContain('Warnings: '.count($lacks).'.')->assertSuccessful();
    }

    public function test_a_host_without_any_part_of_sqlite_says_what_it_needs_without_a_warning(): void
    {
        $this->sqliteLibrary(null, extension: false);

        $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
            ->expectsOutputToContain('Databases: MySQL or MariaDB only (backed up with '.$this->layout->base.'/tools/mysqldump), which needs a MySQL server 8.0.17 or later, or a MariaDB server 10.11 or later. SQLite needs pdo_sqlite on SQLite 3.26.0 or later, and PHP\'s sqlite3 extension.')
            ->doesntExpectOutputToContain('SQLite cannot be used here')
            ->expectsOutputToContain('Warnings: 0.')
            ->assertSuccessful();
    }

    public function test_a_sqlite_version_that_cannot_be_read_is_not_taken_for_too_old(): void
    {
        $this->sqliteLibrary(null, pdo: true);

        $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
            ->expectsOutputToContain('Databases: SQLite (backed up through PHP\'s sqlite3 extension), MySQL or MariaDB')
            ->doesntExpectOutputToContain('SQLite cannot be used here')
            ->assertSuccessful();
        if ($this->sqlite()) {
            $this->installEnv();
            Artisan::call('openpne:install');
            $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
                ->doesntExpectOutputToContain('and OpenPNE needs')
                ->run();
        }
    }

    public function test_the_sqlite_pdo_sqlite_runs_on_is_read(): void
    {
        $this->assertMatchesRegularExpression('/\A3\.\d+\.\d+\z/', (string) $this->app->make(SqliteSupport::class)->libraryVersion());
    }

    public function test_an_installed_site_is_not_told_what_sqlite_lacks(): void
    {
        $this->installEnv();
        $this->sqliteLibrary('3.25.3', extension: false);

        $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
            ->expectsOutputToContain('Databases: MySQL or MariaDB only')
            ->doesntExpectOutputToContain('SQLite cannot be used here')
            ->assertSuccessful();
    }

    // The installed site

    public function test_an_installed_site_set_up_as_the_guide_says_passes(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] Every migration has run.')
            ->expectsOutputToContain('[ OK ] The initial data is there.')
            ->expectsOutputToContain('[ OK ] The database is backed up with '.($this->sqlite() ? 'php artisan openpne:backup-sqlite.' : $this->layout->base.'/tools/'))
            ->doesntExpectOutputToContain('[FAIL]')
            ->assertSuccessful();
    }

    public function test_a_database_a_later_release_migrated_fails(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        DB::table('migrations')->insert(['migration' => '2999_01_01_000001_made_by_a_later_release', 'batch' => 2]);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The database has run migrations this release does not have: 1, the last of them 2999_01_01_000001_made_by_a_later_release.')
            ->doesntExpectOutputToContain('Every migration has run.')
            ->assertFailed();
    }

    public function test_an_env_this_account_cannot_read_is_the_only_thing_said_of_the_settings(): void
    {
        $this->skipUnlessModeBitsBind();
        $this->installEnv();
        $this->app->instance('config_loaded_from_cache', false);
        chmod($this->layout->envFile, 0);
        $this->fakeHost();

        $output = $this->runCheck([]);
        $this->assertStringContainsString('[FAIL] This account cannot read '.$this->layout->envFile, $output);
        $this->assertStringContainsString('Do not make a new APP_KEY', $output);
        $this->assertStringContainsString('[ ?? ] Not checked: this account cannot read .env.', $output);
        $this->assertStringNotContainsString('key:generate', $output);
        $this->assertStringNotContainsString('APP_URL', $output);
        Http::assertNothingSent();
    }

    public function test_a_directory_left_out_of_a_copy_is_said_to_be_missing(): void
    {
        rmdir($this->layout->storage.'/framework/sessions');

        $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] These directories are missing: storage/framework/sessions. Make them in '.$this->layout->base)
            ->doesntExpectOutputToContain('cannot be written to')
            ->assertFailed();
    }

    public function test_files_another_user_left_in_storage_fail(): void
    {
        $this->skipUnlessModeBitsBind();
        $this->installEnv();
        Artisan::call('openpne:install');
        $log = $this->layout->storage.'/logs/laravel.log';
        file_put_contents($log, '');
        $this->assertStringNotContainsString('cannot write to', $this->runCheck(['--only' => 'installed']));

        chmod($log, 0o400);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] Files or directories in storage/ that this account cannot write to: 1, the first of them in '.dirname($log).'.')
            ->assertFailed();
    }

    public function test_a_scheduler_that_once_ran_and_stopped_warns(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $check = fn () => $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en']);
        $check()->doesntExpectOutputToContain('The scheduler has')->assertSuccessful();

        $this->app->useStoragePath($this->layout->storage);
        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
        $check()->expectsOutputToContain('[ OK ] The scheduler has run within a day.')->assertSuccessful();

        touch(SchedulerMark::path($this->layout->storage), time() - 3 * 86_400 - 60);
        $check()->expectsOutputToContain('[WARN] The scheduler has not run for 3 days or more')->assertSuccessful();
    }

    public function test_a_session_domain_that_is_not_the_site_s_fails(): void
    {
        $this->installEnv();
        foreach ([null, '', 'sns.example.com', '.example.com', 'EXAMPLE.com'] as $domain) {
            config(['session.domain' => $domain]);
            $this->assertStringNotContainsString('SESSION_DOMAIN', $this->runCheck(['--only' => 'installed']));
        }
        foreach (['example.net', '.old.example.com', 'ns.example.com'] as $domain) {
            config(['session.domain' => $domain]);
            $this->assertStringContainsString('[FAIL] SESSION_DOMAIN is not the host name', $this->runCheck(['--only' => 'installed']));
        }
    }

    public function test_a_log_that_does_not_exist_warns(): void
    {
        $this->installEnv();
        config(['logging.default' => 'stack', 'logging.channels.stack.channels' => ['daily', 'dayly']]);
        $this->assertStringContainsString('names a log there is none of (dayly)', $this->runCheck(['--only' => 'installed']));

        config(['logging.channels.stack.channels' => ['daily', 'stderr']]);
        $this->assertStringNotContainsString('LOG_STACK', $this->runCheck(['--only' => 'installed']));

        config(['logging.default' => null]);
        $this->assertStringNotContainsString('LOG_STACK', $this->runCheck(['--only' => 'installed']));
    }

    public function test_a_site_without_its_key_is_told_so_and_nothing_else_is_lost(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        Member::factory()->create()->forceFill(['two_factor_secret' => encrypt('secret')])->save();
        config(['app.key' => '']);

        $output = $this->runCheck(['--only' => 'installed']);
        $this->assertStringContainsString('[FAIL] APP_KEY is empty.', $output);
        $this->assertStringContainsString('A site that has members needs the key it had', $output);
        $this->assertStringNotContainsString('could not be read', $output);
    }

    public function test_a_database_that_is_down_is_not_laid_on_the_mail_server(): void
    {
        $this->installEnv();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1], 'mail.from.address' => null]);
        $this->useUnreachableMysql('x');
        config(['cache.default' => 'array']);

        $this->assertStringContainsString('[FAIL] The mail server does not take mail from this site: Connection could not be', $this->runCheck(['--only' => 'installed']));
    }

    public function test_redis_that_does_not_answer_is_named_by_the_settings_that_ask_for_it(): void
    {
        $this->installEnv();
        $nobody = ['host' => '127.0.0.1', 'port' => 1, 'database' => '0'];
        config(['cache.default' => 'redis', 'queue.default' => 'redis', 'database.redis.default' => $nobody, 'database.redis.cache' => $nobody]);

        $this->assertStringContainsString('[FAIL] .env asks for Redis (CACHE_STORE, QUEUE_CONNECTION), ', $this->runCheck(['--only' => 'installed']));
    }

    public function test_jobs_that_failed_this_week_warn(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $job = ['connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => ''];
        DB::table('failed_jobs')->insert([...$job, 'uuid' => 'a', 'failed_at' => now()->subDays(8)]);
        $check = fn () => $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en']);
        $check()->doesntExpectOutputToContain('Jobs that failed')->assertSuccessful();

        DB::table('failed_jobs')->insert([...$job, 'uuid' => 'b', 'failed_at' => now()->subDay()]);
        $check()->expectsOutputToContain('[WARN] Jobs that failed in the last 7 days, mails among them: 1.')->assertSuccessful();
    }

    public function test_the_mail_server_is_signed_in_to(): void
    {
        $this->installEnv();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'username' => 'mail-user', 'password' => 'sentinel-Pa55word']]);

        $output = $this->runCheck(['--only' => 'installed']);
        $this->assertStringContainsString('[FAIL] The mail server does not take mail from this site: Connection could not be established', $output);
        $this->assertStringNotContainsString('sentinel-Pa55word', $output);
    }

    public function test_a_table_that_is_gone_fails_though_every_migration_has_run(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $builder = $this->createPartialMock(DB::connection()->getSchemaBuilder()::class, ['hasTable']);
        $builder->method('hasTable')->willReturnCallback(fn (string $table): bool => $table !== 'diary_comments');
        Schema::swap($builder);

        $this->assertSame(['list' => 'diary_comments'], (new DatabaseHealth)->tables()?->replace);
    }

    public function test_a_database_server_that_takes_less_than_a_file_at_once_warns(): void
    {
        config(['openpne.images.max_upload_kilobytes' => 5120, 'openpne.files.max_upload_kilobytes' => 10240]);

        $this->assertSame(['value' => '1M', 'needed' => '11M'], DatabaseHealth::packetOf(1024 ** 2)?->replace);
        $this->assertSame('10M', DatabaseHealth::packetOf(10 * 1024 ** 2)?->replace['value'], 'the row holds more than the file');
        $this->assertNull(DatabaseHealth::packetOf(16 * 1024 ** 2));
        $this->assertNull((new DatabaseHealth)->packet());
    }

    public function test_an_app_key_that_does_not_open_the_second_factors_fails(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $member = Member::factory()->create();
        $member->forceFill(['two_factor_secret' => encrypt('secret')])->save();
        $check = fn () => $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en']);
        $check()->doesntExpectOutputToContain('second factors')->assertSuccessful();

        $member->forceFill(['two_factor_secret' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encrypt('secret')])->save();
        $check()->expectsOutputToContain('[FAIL] APP_KEY is not the one that members\' second factors were encrypted with')->assertFailed();
    }

    public function test_a_sqlite_file_that_is_locked_or_damaged_fails(): void
    {
        $file = $this->root.'/database.sqlite';
        $open = fn (): PDO => new PDO('sqlite:'.$file);
        $other = $open();
        $other->exec('create table cache (key text primary key, value text, expiration integer)');
        $other->exec("insert into cache values ('a', '', 0), ('b', '', 0)");
        config(['database.connections.check_sqlite' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => 200], 'database.default' => 'check_sqlite']);
        $health = new DatabaseHealth;

        $this->assertSame('db_whole', $health->whole()?->message);
        $this->assertSame('db_writes', $health->writes()?->message);
        $this->assertSame(2, DB::table('cache')->count());

        $other->exec('begin immediate');
        $this->assertSame('db_locked', $health->writes()?->message);
        $other->exec('rollback');
        $other->exec('begin exclusive');
        $this->assertSame('db_locked', $health->whole()?->message);
        $other->exec('rollback');

        // An index made to leave a row out, and then declared as one that leaves none.
        $other->exec("create index by_value on cache (expiration) where key <> 'a'");
        $other->exec('pragma writable_schema = on');
        $other->exec("update sqlite_master set sql = 'create index by_value on cache (expiration)' where name = 'by_value'");
        DB::purge('check_sqlite');
        $this->assertSame('db_index_damaged', $health->whole()?->message);

        $handle = fopen($file, 'r+');
        fseek($handle, 4096);
        fwrite($handle, str_repeat('x', 4096));
        fclose($handle);
        DB::purge('check_sqlite');
        $this->assertSame('db_damaged', $health->whole()?->message);
    }

    public function test_a_site_left_in_maintenance_mode_warns(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $said = 'The site is closed for maintenance. php artisan up opens it.';
        $check = fn () => $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en']);

        $check()->doesntExpectOutputToContain($said)->assertSuccessful();

        $this->maintenance(true);
        $check()->expectsOutputToContain('[WARN] '.$said)->assertSuccessful();
    }

    public function test_a_site_left_read_only_warns(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $check = fn () => $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en']);
        $check()->doesntExpectOutputToContain('can only be read')->assertSuccessful();

        $this->app->useStoragePath($this->layout->storage);
        Artisan::call('openpne:read-only', ['state' => 'on']);
        $check()->expectsOutputToContain('[WARN] The site can only be read. php artisan openpne:read-only off lets members write again.')->assertSuccessful();
    }

    public function test_maintenance_mode_kept_in_a_store_that_does_not_answer_leaves_the_rest_checked(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $mode = $this->createStub(MaintenanceMode::class);
        $mode->method('active')->willThrowException(new RuntimeException('no such table: cache'));
        $this->app->instance(MaintenanceMode::class, $mode);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] The site\'s top directory has its .htaccess.')
            ->doesntExpectOutputToContain('closed for maintenance')
            ->assertSuccessful();
    }

    public function test_an_installed_sqlite_site_fails_without_the_extension_and_below_the_library_setup_takes(): void
    {
        if (! $this->sqlite()) {
            $this->markTestSkipped('The site is on MySQL.');
        }
        $this->installEnv();
        Artisan::call('openpne:install');
        $this->sqliteLibrary('3.25.3', extension: false);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('PHP on the command line has no sqlite3 extension, and the backup of an SQLite database (php artisan openpne:backup-sqlite, docs/updating.md) needs it.')
            ->expectsOutputToContain('PHP on the command line runs on SQLite 3.25.3, and OpenPNE needs 3.26.0 or later.')
            ->assertFailed();
    }

    public function test_an_installed_sqlite_site_passes_at_the_library_setup_takes(): void
    {
        if (! $this->sqlite()) {
            $this->markTestSkipped('The site is on MySQL.');
        }
        $this->installEnv();
        Artisan::call('openpne:install');
        $this->sqliteLibrary('3.26.0');

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] The database is backed up with php artisan openpne:backup-sqlite.')
            ->doesntExpectOutputToContain('and OpenPNE needs')
            ->doesntExpectOutputToContain('[FAIL]')
            ->assertSuccessful();
    }

    public function test_each_setting_a_production_site_needs_fails_when_it_is_off(): void
    {
        $this->installEnv(0o644);
        unlink($this->layout->base.'/.htaccess');
        $this->sqliteLibrary('3.40.0', extension: false);
        unlink($this->layout->base.'/tools/mysqldump');
        config(['app.env' => 'local', 'app.debug' => true, 'app.key' => '', 'app.url' => 'http://sns.example.com/sub']);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('.env is mode 644, readable by others: chmod 600 '.$this->layout->envFile)
            ->expectsOutputToContain('APP_ENV is local')
            ->expectsOutputToContain('APP_DEBUG is on')
            ->expectsOutputToContain('APP_KEY is empty')
            ->expectsOutputToContain('APP_URL is http://sns.example.com/sub:')
            ->expectsOutputToContain($this->sqlite() ? 'PHP on the command line has no sqlite3 extension, and the backup of an SQLite database' : 'on PATH, and the backup of')
            ->expectsOutputToContain('The initial data is missing: php artisan openpne:install')
            ->expectsOutputToContain($this->layout->base.'/.htaccess is missing')
            ->assertFailed();
    }

    public function test_the_php_the_lines_name_is_shown_and_said_where_path_s_php_is_another(): void
    {
        $binary = $this->root.'/pkg/php-8.4.1/bin/php';
        mkdir(dirname($binary), 0o755, true);
        file_put_contents($binary, "#!/bin/sh\n");
        chmod($binary, 0o755);
        $php = $this->layout->base.'/tools/php8.4';
        symlink($binary, $php);
        unlink($this->layout->base.'/tools/php');
        $this->tool('php');
        $this->app->instance(PhpCommand::class, new PhpCommand($binary, '8.4.1'));

        $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
            ->expectsOutputToContain('PHP on the command line: '.PHP_VERSION.' ('.$php.').');

        $this->installEnv();
        config(['app.key' => '']);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('For a new site: '.$php.' artisan key:generate')
            ->expectsOutputToContain('The initial data is missing: '.$php.' artisan openpne:install')
            ->expectsOutputToContain($this->sqlite() ? 'The database is backed up with '.$php.' artisan openpne:backup-sqlite.' : '[ OK ] The database is backed up with')
            ->assertFailed();

        touch($this->root.'/blank.sqlite');
        config([
            'database.connections.blank' => ['driver' => 'sqlite', 'database' => $this->root.'/blank.sqlite', 'prefix' => ''],
            'database.default' => 'blank',
        ]);
        $this->sqliteLibrary('3.26.0', extension: false);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('The database has no tables yet: '.$php.' artisan openpne:install')
            ->expectsOutputToContain('backup of an SQLite database ('.$php.' artisan openpne:backup-sqlite, docs/updating.md)')
            ->assertFailed();

        $memory = (new BeforeInstallCheck($this->layout, $this->app->make(SqliteSupport::class), $this->app->make(PhpCommand::class), '100M'))->run(true);
        $line = collect($memory)->firstWhere('id', 'cli.memory');
        $this->assertSame($php, $line->replace['php']);
        $this->assertStringContainsString($php.' -d memory_limit=', __('console.check.'.$line->message, $line->replace, 'en'));
        $this->assertFileDoesNotExist($this->layout->base.'/tools/ran');
    }

    public function test_mariadb_s_mysqldump_is_named_as_setup_names_it(): void
    {
        $tools = $this->layout->base.'/tools';
        $dump = $this->root.'/pkg/mariadb-11.4.2/bin/mariadb-dump';
        mkdir(dirname($dump), 0o755, true);
        file_put_contents($dump, "#!/bin/sh\n");
        chmod($dump, 0o755);
        unlink($tools.'/mysqldump');
        symlink($dump, $tools.'/mysqldump');
        symlink($dump, $tools.'/mariadb-dump');
        $this->sqliteLibrary(null, extension: false);

        $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'en'])
            ->expectsOutputToContain('Databases: MySQL or MariaDB only (backed up with '.$tools.'/mariadb-dump)')
            ->assertSuccessful();

        $this->installEnv();
        mkdir($this->layout->dataDirectory(), 0o700);
        copy($this->layout->base.'/.htaccess', $this->layout->dataDirectory().'/.htaccess');
        $this->useUnreachableMysql('secret');
        file_put_contents($this->layout->mysqlOptionFile(), "[client]\n");
        chmod($this->layout->mysqlOptionFile(), 0o600);
        Process::fake();
        $this->assertStringContainsString('The database is backed up with '.$tools.'/mariadb-dump.', $this->runCheck(['--only' => 'installed']));
        Process::assertRan(fn (PendingProcess $process): bool => $process->command[0] === $tools.'/mariadb-dump');
    }

    public function test_pending_migrations_are_counted(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $migrations = $this->root.'/migrations';
        mkdir($migrations);
        file_put_contents($migrations.'/2999_01_01_000000_later.php', '<?php return new class extends Illuminate\Database\Migrations\Migration {};');
        $this->app->make('migrator')->path($migrations);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('Migrations not yet run: 1.')
            ->assertFailed();
    }

    public function test_the_data_directory_is_judged_only_where_it_exists(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->doesntExpectOutputToContain('openpne-data')
            ->assertSuccessful();

        mkdir($this->layout->dataDirectory(), 0o755);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain($this->layout->dataDirectory().'/.htaccess is missing')
            ->expectsOutputToContain($this->layout->dataDirectory().' is mode 755')
            ->assertFailed();

        file_put_contents($this->layout->dataDirectory().'/.htaccess', "RewriteEngine On\n");
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain($this->layout->dataDirectory().'/.htaccess is missing or not the release\'s top .htaccess')
            ->assertFailed();

        copy($this->layout->base.'/.htaccess', $this->layout->dataDirectory().'/.htaccess');
        chmod($this->layout->dataDirectory(), 0o700);
        // On the MySQL lane the option file is judged too, and its dump is not run.
        file_put_contents($this->layout->mysqlOptionFile(), "[client]\n");
        chmod($this->layout->mysqlOptionFile(), 0o600);
        Process::fake();
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])->assertSuccessful();
    }

    public function test_the_mysql_backup_settings_are_tried_with_a_schema_only_dump_and_never_print_the_password(): void
    {
        $this->installEnv();
        $this->tool('mysqldump');
        mkdir($this->layout->dataDirectory(), 0o700);
        copy($this->layout->base.'/.htaccess', $this->layout->dataDirectory().'/.htaccess');
        $this->useUnreachableMysql('sentinel-Pa55word');
        $file = $this->layout->mysqlOptionFile();

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain($file.' is missing')
            ->assertFailed();

        file_put_contents($file, "[client]\n");
        chmod($file, 0o644);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain($file.' is mode 644')
            ->assertFailed();

        chmod($file, 0o600);
        Process::fake(['*' => Process::result(exitCode: 2, errorOutput: "mysqldump: Got error: 1045: Access denied for user 'site' (using password sentinel-Pa55word)\nmore")]);
        $output = $this->runCheck(['--only' => 'installed']);
        $this->assertStringContainsString("The MySQL backup fails with the settings in openpne-data/: mysqldump: Got error: 1045: Access denied for user 'site' (using password …)", $output);
        $this->assertStringNotContainsString('sentinel-Pa55word', $output);
        $this->assertStringNotContainsString((string) config('app.key'), $output);

        Process::fake();
        $this->runCheck(['--only' => 'installed']);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [
            $this->layout->base.'/tools/mysqldump', '--defaults-extra-file='.$file, '--no-data',
            '--single-transaction', '--no-tablespaces', 'site_db',
        ]);
    }

    public function test_jobs_left_waiting_in_the_database_queue_fail(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        config(['queue.default' => 'database']);
        $job = ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'created_at' => time()];
        DB::table('jobs')->insert([...$job, 'available_at' => time() - 60]);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('No job has waited in the queue longer than ten minutes.')
            ->assertSuccessful();

        DB::table('jobs')->insert([...$job, 'available_at' => time() - SettingsCheck::STALE_JOB_SECONDS - 60]);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('waited in the queue longer than ten minutes: 1.')
            ->assertFailed();
    }

    public function test_a_schedule_offset_is_reported_and_a_bad_one_fails(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');

        config(['openpne.schedule.offset_minutes' => '30']);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('Scheduled tasks run 30 minutes after their times.')
            ->assertSuccessful();

        config(['openpne.schedule.offset_minutes' => '7']);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] OPENPNE_SCHEDULE_OFFSET_MINUTES is not a multiple of 5 from 0 to 1435')
            ->assertFailed();
    }

    public function test_mail_written_to_the_log_is_a_warning_and_says_when_the_log_drops_it(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        config(['mail.default' => 'log', 'mail.mailers.log.channel' => null, 'logging.default' => 'daily']);

        config(['logging.channels.daily.level' => 'debug']);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[WARN] Mail is not sent: MAIL_MAILER=log')
            ->assertSuccessful();

        config(['logging.channels.daily.level' => 'warning']);
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[WARN] Mail is neither sent nor kept')
            ->assertSuccessful();
    }

    public function test_a_new_site_is_told_what_nobody_has_set_yet_without_failing(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        config(['app.name' => 'OpenPNE', 'mail.from.address' => 'hello@example.com']);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[WARN] The site still has its initial name, OpenPNE')
            ->expectsOutputToContain("[WARN] Mail has no sender address of the site's own")
            ->expectsOutputToContain('[WARN] Nobody can open the admin panel')
            ->assertSuccessful();

        config(['mail.from.address' => 'sns@site.test']);
        $this->setSnsSetting(SnsSettingKey::SnsName, 'OpenPNE');
        $this->setSnsSetting(SnsSettingKey::AdminMailAddress, 'hello@example.com');
        Member::factory()->administrator()->create();
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] The site has a name of its own.')
            ->expectsOutputToContain("[WARN] The administrator's email address is not set or is still an example")
            ->expectsOutputToContain('[ OK ] The site has an administrator.')
            ->assertSuccessful();

        $this->setSnsSetting(SnsSettingKey::AdminMailAddress, 'owner@site.test');
        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain("[ OK ] The administrator's email address is set.")
            ->doesntExpectOutputToContain('[WARN]')
            ->assertSuccessful();
    }

    public function test_a_site_without_the_keys_ai_apps_sign_in_with_is_told_unless_its_mcp_server_is_off(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $before = Passport::$keyPath;
        $this->beforeApplicationDestroyed(function () use ($before): void {
            Passport::$keyPath = $before;
        });
        $check = fn () => $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en']);

        $check()->expectsOutputToContain('[ OK ] AI apps can sign in.');

        Passport::loadKeysFrom(sys_get_temp_dir().'/openpne-check-keys-none');
        $check()->expectsOutputToContain('[WARN] Members cannot connect their own AI');

        $dir = sys_get_temp_dir().'/openpne-check-keys-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($dir));
        Passport::loadKeysFrom($dir);
        file_put_contents($dir.'/oauth-private.key', 'a key');
        $check()->expectsOutputToContain('[WARN] This account cannot use the keys');
        file_put_contents($dir.'/oauth-public.key', '');
        $check()->expectsOutputToContain('[WARN] This account cannot use the keys');

        $this->setSnsSetting(Feature::Mcp->settingKey(), false);
        $check()->doesntExpectOutputToContain('This account cannot use the keys');
        Passport::loadKeysFrom($dir.'/none');
        $check()->doesntExpectOutputToContain('Members cannot connect their own AI');
    }

    public function test_an_administrator_who_cannot_sign_in_is_not_counted(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        Member::factory()->administrator()->create(['is_login_rejected' => true]);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[WARN] Nobody can open the admin panel');
    }

    public function test_a_database_that_does_not_answer_is_named_without_its_password(): void
    {
        $this->installEnv();
        $this->useUnreachableMysql('sentinel-Pa55word');

        $output = $this->runCheck(['--only' => 'installed']);

        $this->assertStringContainsString('[FAIL] The database server is not reached:', $output);
        $this->assertStringNotContainsString('sentinel-Pa55word', $output);
    }

    /** @return array<string, array{string, string}> */
    public static function oldServers(): array
    {
        return [
            'MariaDB' => ['10.6.28-MariaDB-ubu2204', 'MariaDB 10.6.28, and OpenPNE runs on MariaDB 10.11 or later only'],
            'MySQL' => ['8.0.16', 'MySQL 8.0.16, and OpenPNE runs on MySQL 8.0.17 or later only'],
        ];
    }

    #[DataProvider('oldServers')]
    public function test_a_site_on_a_server_below_the_floor_fails_even_where_it_answers(string $version, string $said): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $this->fakeDatabaseServer($version);

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] The database (')
            ->expectsOutputToContain("[FAIL] The database server is {$said}, even where the site seems to work.")
            ->expectsOutputToContain('[ OK ] Every migration has run.')
            ->assertFailed();
    }

    public function test_a_driver_that_does_not_fit_the_server_fails(): void
    {
        $this->installEnv();
        Artisan::call('openpne:install');
        $driver = (string) DB::connection()->getDriverName();
        $this->fakeDatabaseServer($driver === 'mariadb' ? '8.4.11' : '10.11.19-MariaDB-ubu2204');

        $this->artisan('openpne:check', ['--only' => 'installed', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The database server is '.($driver === 'mariadb' ? 'MySQL 8.4.11, but DB_CONNECTION is mariadb' : "MariaDB 10.11.19, but DB_CONNECTION is {$driver}"))
            ->assertFailed();
    }

    public function test_a_db_url_that_sets_another_driver_than_db_connection_fails(): void
    {
        $this->installEnv();
        $this->useUnreachableMysql('sentinel-Pa55word');
        config(['database.connections.check_mysql.driver' => 'mariadb', 'database.connections.check_mysql.url' => 'mysql://site:sentinel-Pa55word@127.0.0.1:1/site_db']);
        $this->fakeDatabaseServer('10.11.19-MariaDB-ubu2204');

        $output = $this->runCheck(['--only' => 'installed']);

        $this->assertStringContainsString('[FAIL] DB_CONNECTION is mariadb, but DB_URL in .env names the mysql driver', $output);
        $this->assertStringContainsString('Make both name the driver of your database', $output);
        $this->assertStringNotContainsString('sentinel-Pa55word', $output);
    }

    public function test_a_db_url_naming_sqlite_under_a_mysql_connection_fails(): void
    {
        $this->installEnv();
        $this->useUnreachableMysql('');
        config(['database.connections.check_mysql.url' => 'sqlite:///:memory:']);

        $this->assertStringContainsString('[FAIL] DB_CONNECTION is mysql, but DB_URL in .env names the sqlite driver', $this->runCheck(['--only' => 'installed']));
    }

    public function test_a_mariadb_server_refusing_the_connection_is_named_beside_the_refusal(): void
    {
        $this->installEnv();
        $this->useUnreachableMysql('sentinel-Pa55word');
        $this->fakeDatabaseServer('10.6.28-MariaDB-ubu2204');

        $output = $this->runCheck(['--only' => 'installed']);

        $this->assertStringContainsString('[FAIL] The database server is not reached:', $output);
        $this->assertStringContainsString('[FAIL] The database server is MariaDB 10.6.28', $output);
    }

    public function test_the_language_follows_the_option_then_the_shell_then_app_locale(): void
    {
        $this->artisan('openpne:check', ['--only' => 'before', '--lang' => 'ja'])
            ->expectsOutputToContain('インストール前に確認できること')
            ->assertSuccessful();

        $saved = getenv('LANG');
        try {
            putenv('LANG=en_US.UTF-8');
            config(['app.locale' => 'ja']);
            $this->artisan('openpne:check', ['--only' => 'before'])->expectsOutputToContain('Before installing');

            putenv('LANG=C.UTF-8');
            $this->artisan('openpne:check', ['--only' => 'before'])->expectsOutputToContain('インストール前に確認できること');

            putenv('LANG=ja_JP.UTF-8');
            config(['app.locale' => 'en']);
            $this->artisan('openpne:check', ['--only' => 'before'])->expectsOutputToContain('インストール前に確認できること');
        } finally {
            putenv($saved === false ? 'LANG' : "LANG={$saved}");
        }
    }

    /** @return array<string, array{string}> */
    public static function serversBelowTheFloor(): array
    {
        return ['MariaDB' => ['10.6.28-MariaDB-ubu2204'], 'MySQL' => ['8.0.16']];
    }

    #[DataProvider('serversBelowTheFloor')]
    public function test_the_lines_naming_a_server_below_the_floor_fill_in_every_version_in_both_languages(string $version): void
    {
        $server = DatabaseServer::fromVersion($version);
        $replace = ['server' => $server->name(), 'minimum' => $server->minimum(), 'path' => '.env', ...DatabaseServer::minimums()];

        foreach (['en', 'ja'] as $lang) {
            foreach (['check.db_server_old', 'setup.db_server_old', 'setup.mysql_server_old', 'setup.mysql_server_old_no_sqlite'] as $key) {
                $line = CheckCommand::translate($key, $replace, $lang);
                $this->assertStringContainsString($server->name(), $line);
                $this->assertStringContainsString($server->minimum(), $line);
                $this->assertDoesNotMatchRegularExpression('/:[a-z]/', $line, "{$lang} {$key}");
            }
            foreach (['setup.db_server_old', 'setup.mysql_server_old_no_sqlite'] as $key) {
                $line = CheckCommand::translate($key, $replace, $lang);
                $this->assertMatchesRegularExpression('/MySQL (server )?8\.0\.17 .*MariaDB (server )?10\.11 /', $line, "{$lang} {$key}");
            }
        }
    }

    public function test_every_line_resolves_in_both_languages(): void
    {
        $this->installEnv();
        $this->fakeHost();

        foreach (['en', 'ja'] as $lang) {
            $this->assertStringNotContainsString('console.check.', $this->runCheck(['--lang' => $lang]));
        }
        $this->assertSame(array_keys((require lang_path('en/console.php'))['check']), array_keys((require lang_path('ja/console.php'))['check']));
    }

    // From the web

    public function test_a_site_served_from_public_passes_and_leaves_no_file_behind(): void
    {
        $this->installEnv();
        $this->fakeHost();

        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] The document root is '.$this->layout->public.'.')
            ->expectsOutputToContain('[ OK ] The site\'s own files cannot be read from the web.')
            ->expectsOutputToContain('[ OK ] The web runs PHP 8.5.0 (fpm-fcgi)')
            ->expectsOutputToContain('[ OK ] The web runs PHP as this account.')
            ->expectsOutputToContain('[ OK ] No header that a proxy in front adds reached the site')
            ->doesntExpectOutputToContain('[FAIL]')
            ->assertSuccessful();

        $this->assertSame([], $this->probeFiles());
        Http::assertSent(fn (Request $request): bool => $request->hasHeader(WebCheck::HEADER) && str_ends_with($request->url(), '.php'));
    }

    public function test_a_document_root_on_the_release_is_named_whether_or_not_its_403_works(): void
    {
        $this->installEnv();
        $this->fakeHost(['root' => 'release']);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The document root is '.$this->layout->base.', the site\'s own directory')
            ->expectsOutputToContain('[ ?? ] Whether the site\'s own files can be read from the web is checked once the document root is right.')
            ->expectsOutputToContain('[ ?? ] The web\'s PHP is checked once the document root is right.')
            ->assertFailed();

        $this->fakeHost(['root' => 'release', 'deny' => false]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The document root is '.$this->layout->base)
            ->expectsOutputToContain('[FAIL] Files in these directories can be read from the web, .env and the database among them: '.$this->layout->base.', '.$this->layout->storage.'.')
            ->assertFailed();
    }

    public function test_a_server_that_leaves_subdirectories_unprotected_is_caught_through_storage(): void
    {
        $this->installEnv();
        $this->fakeHost(['root' => 'release', 'deny' => 'top-only']);

        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('can be read from the web, .env and the database among them: '.$this->layout->storage.'.')
            ->assertFailed();
    }

    public function test_each_answer_for_the_public_file_names_its_own_cause(): void
    {
        $this->installEnv();
        $cases = [
            403 => 'refuses with 403. Make the document root '.$this->layout->public.'. If it already is, the server applies the rules of '.$this->layout->base.' to public/ as well (RewriteOptions InheritDown)',
            404 => 'answers 404 for a file in '.$this->layout->public.': the document root is elsewhere.',
            500 => 'the server refuses the site\'s .htaccess. It needs mod_rewrite, and AllowOverride FileInfo',
            200 => 'answers with a page that is not this site\'s file',
            502 => 'answers 502 for a file in',
        ];
        foreach ($cases as $status => $words) {
            $this->fakeHost(['status' => $status]);
            $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
                ->expectsOutputToContain($words)
                ->assertFailed();
        }

        $this->fakeHost(['status' => 'unreachable']);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain(self::URL.' cannot be reached: cURL error 6: Could not resolve host: sns.example.com. The domain')
            ->expectsOutputToContain('[ ?? ] Whether the site\'s own files can be read from the web is checked once the document root is right.')
            ->assertFailed();

        $this->fakeHost(['status' => 301]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain(self::URL.' redirects to https://www.sns.example.com/')
            ->assertFailed();
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://www.'));
    }

    public function test_what_stands_between_the_web_server_and_the_pages_is_named(): void
    {
        $this->installEnv();
        $cases = [
            '[FAIL] /up answers 502: the web server gets no answer from PHP.' => ['up' => [502, '']],
            '[FAIL] /up answers 404: '.$this->layout->public.'/.htaccess is missing' => ['up' => [404, '']],
            '[FAIL] The login page answers 500' => ['login' => [500, '']],
            '[FAIL] The login page comes back empty.' => ['login' => [200, "\n"]],
            '[WARN] The web server refuses to take 11M at once (413)' => ['large' => 413],
            '[ OK ] The login page opens.' => ['large' => 403],
        ];
        foreach ($cases as $words => $host) {
            $this->fakeHost($host);
            $this->assertStringContainsString($words, $this->runCheck(['--only' => 'web']));
        }

        touch($this->layout->public.'/.htaccess');
        $this->fakeHost(['up' => [404, '']]);
        $this->assertStringContainsString('the web server does not apply the rules in ', $this->runCheck(['--only' => 'web']));

        unlink($this->layout->public.'/build/manifest.json');
        $this->fakeHost();
        $this->assertStringContainsString('[FAIL] '.$this->layout->public.'/build is missing or not whole', $this->runCheck(['--only' => 'web']));
    }

    public function test_the_login_page_of_a_closed_site_is_not_judged(): void
    {
        $this->installEnv();
        $this->maintenance(true);
        $this->fakeHost(['login' => [503, '']]);

        $this->assertStringNotContainsString('login page', $this->runCheck(['--only' => 'web']));
    }

    public function test_a_certificate_near_its_end_warns_by_how_long_it_was_made_for(): void
    {
        $day = 86_400;
        $now = time();
        foreach ([[-60, 30, false], [-80, 10, true], [-5, 2, false], [-6, 0.5, true]] as [$from, $to, $warns]) {
            $page = new FetchedPage(200, '', certificate: ['from' => $now + $from * $day, 'to' => (int) ($now + $to * $day)]);
            $this->assertCount($warns ? 1 : 0, (new ReflectionMethod(WebCheck::class, 'certificate'))->invoke($this->app->make(WebCheck::class, ['layout' => $this->layout]), $page));
        }
    }

    public function test_what_the_web_php_answers_is_judged(): void
    {
        $this->installEnv();
        $this->fakeHost(['php' => ['version' => '8.4.28', 'sapi' => 'cgi-fcgi', 'missing' => ['intl', 'pdo_sqlite', 'pdo_mysql'],
            'ini' => ['memory_limit' => '128M', 'upload_max_filesize' => '2M', 'post_max_size' => '8M', 'opcache.file_cache' => '']]]);

        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The web runs PHP 8.4.28 (the command line runs '.PHP_VERSION.'): choose 8.5 or later')
            ->expectsOutputToContain('[FAIL] PHP extensions missing on the web: intl, pdo_')
            ->expectsOutputToContain('[ OK ] memory_limit on the web: 128M. An upload of up to 12,713,984 pixels fits in it and this site takes up to 12,600,000')
            ->expectsOutputToContain('[WARN] Upload sizes on the web are too small (upload_max_filesize 2M, post_max_size 8M): set them to at least 10M and 31M')
            ->expectsOutputToContain('[WARN] The web runs PHP as CGI (cgi-fcgi)')
            ->assertFailed();
    }

    public function test_mail_switched_off_for_one_php_and_not_for_the_other_fails(): void
    {
        $this->installEnv();
        $this->fakeHost();
        $this->assertStringNotContainsString('OPENPNE_MAIL_ENABLED', $this->runCheck(['--only' => 'web', '--lang' => 'en']));

        $this->fakeHost(['php' => ['mail_enabled' => 'false']]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] OPENPNE_MAIL_ENABLED is false for the web and not for the command line')
            ->assertFailed();

        config(['openpne.mail_enabled' => false]);
        $this->assertStringNotContainsString('OPENPNE_MAIL_ENABLED', $this->runCheck(['--only' => 'web', '--lang' => 'en']));
        $this->fakeHost();
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] OPENPNE_MAIL_ENABLED is false for the command line and not for the web')
            ->assertFailed();
    }

    public function test_the_web_memory_limit_is_judged_against_the_gd_pixel_limit(): void
    {
        $this->installEnv();
        config(['openpne.images.processor' => 'gd', 'openpne.images.max_source_pixels' => 0, 'openpne.images.max_upload_kilobytes' => 5120]);

        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '64M']]]);
        $output = $this->runCheck(['--only' => 'web']);
        $this->assertStringContainsString('[WARN] memory_limit on the web is 64M, which an upload of up to 4,325,376 pixels fits in, but this site takes up to 12,600,000', $output);
        $this->assertStringContainsString('Set OPENPNE_IMAGE_MAX_SOURCE_PIXELS to 4,325,376 or less, or memory_limit to 128M or more', $output);

        // Nothing fits, so no pixel limit is offered: a value of 0 or less would mean the default again.
        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '30M']]]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[WARN] memory_limit on the web is 30M, too small to take a picture. Set it to 128M or more')
            ->doesntExpectOutputToContain('OPENPNE_IMAGE_MAX_SOURCE_PIXELS');

        config(['openpne.images.max_source_pixels' => 25_600_000]);
        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '256M']]]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] memory_limit on the web: 256M. An upload of up to 29,491,200 pixels fits in it and this site takes up to 25,600,000');

        // Without OPcache the compiled code is held in the request too.
        config(['openpne.images.max_source_pixels' => 0]);
        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '128M', 'opcache.enable' => '0']]]);
        $output = $this->runCheck(['--only' => 'web']);
        $this->assertStringContainsString('which an upload of up to 6,422,528 pixels fits in, but this site takes up to 12,600,000', $output);
        $this->assertStringContainsString('or memory_limit to 176M or more', $output);
        $this->assertStringContainsString('[WARN] OPcache is off in the web\'s PHP', $output);
        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '256M']]]);

        // Above what the side limit lets a picture count as, the cap is never met.
        config(['openpne.images.max_source_pixels' => 50_000_000]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] memory_limit on the web: 256M. An upload of up to 29,491,200 pixels fits in it and this site takes up to 25,600,000');

        // A system libgd allocates outside memory_limit, so the size a process grows to is stated instead.
        config(['openpne.images.max_source_pixels' => 0]);
        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '64M'], 'gd_bundled' => false]]);
        $output = $this->runCheck(['--only' => 'web']);
        $this->assertStringContainsString('[WARN] memory_limit on the web is 64M, below PHP\'s default of 128M', $output);
        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '128M'], 'gd_bundled' => false]]);
        $output = $this->runCheck(['--only' => 'web']);
        $this->assertStringContainsString('[ OK ] memory_limit on the web: 128M. This PHP\'s GD is the system\'s libgd', $output);
        $this->assertStringContainsString('(12,600,000 pixels) a PHP process grows to about 128M', $output);

        config(['openpne.images.processor' => 'imgproxy']);
        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '128M']]]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] memory_limit on the web: 128M.');
        $this->fakeHost(['php' => ['ini' => ['memory_limit' => '64M']]]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[WARN] memory_limit on the web is 64M, below PHP\'s default of 128M that the site is sized for. Set it to 128M or more');
    }

    /** @return iterable<string, array{string, string, bool, bool, string, ?string}> */
    public static function commandMemoryCases(): iterable
    {
        yield 'bundled GD without OPcache holds a source up to the byte cap from 206M' => ['gd', '205M', true, false, 'cli_memory_images_low', '206M'];
        yield 'bundled GD without OPcache at 206M' => ['gd', '206M', true, false, 'cli_memory', null];
        yield 'bundled GD with OPcache at 158M' => ['gd', '158M', true, true, 'cli_memory', null];
        yield 'bundled GD with OPcache below 158M' => ['gd', '157M', true, true, 'cli_memory_images_low', '158M'];
        yield 'bundled GD unlimited' => ['gd', '-1', true, false, 'cli_memory', null];
        yield 'system libgd is held to the floor only' => ['gd', '128M', false, false, 'cli_memory', null];
        yield 'system libgd below the floor' => ['gd', '100M', false, false, 'cli_memory_low', '128M'];
        yield 'imgproxy is held to the floor only' => ['imgproxy', '128M', true, false, 'cli_memory', null];
        yield 'imgproxy below the floor' => ['imgproxy', '100M', true, false, 'cli_memory_low', '128M'];
    }

    #[DataProvider('commandMemoryCases')]
    public function test_the_command_line_memory_limit_is_judged_against_what_its_commands_decode(string $processor, string $limit, bool $bundled, bool $opcache, string $message, ?string $asked): void
    {
        config(['openpne.images.processor' => $processor, 'openpne.images.max_source_pixels' => 0, 'openpne.images.max_source_kilobytes' => 0, 'openpne.images.max_upload_kilobytes' => 5120, 'openpne.images.max_upload_dimension' => 5000]);

        $finding = BeforeInstallCheck::commandMemory($limit, $bundled, $opcache, 'php');

        $this->assertSame($message, $finding->message);
        $this->assertSame($asked, $finding->replace['needed'] ?? $finding->replace['minimum'] ?? null);
    }

    public function test_upload_sizes_of_zero_are_no_limit(): void
    {
        $this->installEnv();
        $this->fakeHost(['php' => ['ini' => ['upload_max_filesize' => '0', 'post_max_size' => '0']]]);

        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] Upload sizes on the web: upload_max_filesize 0, post_max_size 0.')
            ->assertSuccessful();
    }

    public function test_a_web_php_with_nowhere_to_put_an_upload_fails(): void
    {
        $this->installEnv();
        $this->fakeHost(['php' => ['stores_uploads' => false]]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The web\'s PHP has no directory to put an upload in')
            ->assertFailed();
    }

    public function test_the_web_heading_does_not_repeat_a_url_with_a_user_in_it(): void
    {
        $this->installEnv();
        config(['app.url' => 'https://site:sentinel-Pa55word@sns.example.com']);

        $output = $this->runCheck(['--only' => 'web']);

        $this->assertStringContainsString('From the web (…)', $output);
        $this->assertStringNotContainsString('sentinel-Pa55word', $output);
    }

    public function test_an_app_url_under_a_path_is_refused_for_the_modern_pages_and_both_parts_say_so(): void
    {
        $this->installEnv();
        config(['app.url' => 'https://example.com/sns/']);

        $output = $this->runCheck(['--only' => 'installed']).$this->runCheck(['--only' => 'web']);

        $this->assertStringContainsString('[FAIL] APP_URL is https://example.com/sns/, with a path after the host name.', $output);
        $this->assertStringContainsString('[ ?? ] Not checked: APP_URL has a path after the host name', $output);
        $this->assertStringNotContainsString('not an https:// address', $output);
    }

    public function test_an_app_url_ending_in_slashes_passes_as_setup_takes_it(): void
    {
        $this->installEnv();
        config(['app.url' => self::URL.'//']);

        $this->assertStringContainsString('[ OK ] APP_URL is '.self::URL.'//.', $this->runCheck(['--only' => 'installed']));
    }

    public function test_the_parent_address_is_not_repeated_with_a_user_in_it(): void
    {
        $this->installEnv();
        $this->fakeHost([]);

        $output = $this->runCheck(['--only' => 'web', '--parent-url' => 'https://site:sentinel-Pa55word@account.example.net/holder']);

        $this->assertStringContainsString('[ ?? ] … does not show the directory holding the site', $output);
        $this->assertStringNotContainsString('sentinel-Pa55word', $output);
    }

    /** @return iterable<string, array{array<string, int|null>, string, string}> */
    public static function liveCases(): iterable
    {
        $secret = str_repeat('s', 32);
        yield 'both ways work' => [[], $secret, '[ OK ] An open talk or message conversation is told at once'];
        yield 'a short secret' => [[], 'short', '[FAIL] OPENPNE_LIVE_URL is set, but OPENPNE_LIVE_SECRET has fewer than 32 characters'];
        yield 'not running' => [['hub' => null], $secret, '[WARN] bin/live-hub.php does not answer at http://127.0.0.1:7070'];
        yield 'another secret' => [['hub' => 401], $secret, '[FAIL] bin/live-hub.php answers 401'];
        yield 'the web server does not pass it on' => [['live' => 404], $secret, '[FAIL] /.well-known/mercure answers 404'];
    }

    /** @param array<string, int|null> $host */
    #[DataProvider('liveCases')]
    public function test_the_way_to_the_live_hub_is_tried_from_php_and_from_the_web(array $host, string $secret, string $expected): void
    {
        $this->installEnv();
        $this->fakeHost($host);
        $this->assertStringNotContainsString('live-hub', $this->runCheck(['--only' => 'web']));

        config(['openpne.live.url' => 'http://127.0.0.1:7070', 'openpne.live.secret' => $secret]);

        $this->assertStringContainsString($expected, $this->runCheck(['--only' => 'web']));
    }

    public function test_a_web_php_running_as_another_user_fails(): void
    {
        $this->skipUnlessModeBitsBind();
        $this->installEnv();
        $this->assertNotSame(fileowner($this->layout->envFile), fileowner('/'));
        $this->fakeHost(['php' => ['wrote' => 'another user']]);

        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The web runs PHP as another user than this account.')
            ->assertFailed();
        $this->assertSame([], $this->probeFiles());
    }

    public function test_a_web_php_that_cannot_write_or_is_not_run_fails(): void
    {
        $this->installEnv();
        $this->fakeHost(['php' => ['wrote' => false]]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The web\'s PHP cannot write to '.$this->layout->storage.'/framework')
            ->assertFailed();

        $this->fakeHost(['php' => 'source', 'up' => [200, "<?php\n\nrequire __DIR__.'/../vendor/autoload.php';\n"]]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] /up came back as the source of index.php')
            ->expectsOutputToContain('[FAIL] PHP is not run for .php files')
            ->assertFailed();

        touch($this->layout->public.'/.htaccess');
        $this->fakeHost(['up' => [404, 'Not Found']]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] /up answers 404: the web server does not apply the rules in '.$this->layout->public.'/.htaccess')
            ->assertFailed();

        // A warning printed before the answer is PHP that ran, not its source come back.
        $this->fakeHost(['php' => ['prefix' => "Warning: something on line 1\n"]]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The web\'s PHP could not be asked (200)')
            ->assertFailed();

        $this->fakeHost(['up' => [500, 'Composer detected issues in your platform: Your Composer dependencies require a PHP version ">= 8.5.0".']]);
        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[FAIL] The site stops at Composer\'s check of the PHP version')
            ->assertFailed();
    }

    public function test_a_web_php_with_neither_bcmath_nor_gmp_warns_without_failing(): void
    {
        $this->installEnv();
        $this->fakeHost(['php' => ['missing' => ['bcmath']]]);

        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[WARN] Neither bcmath nor gmp is loaded in the web\'s PHP')
            ->expectsOutputToContain('Warnings: 1.')
            ->assertSuccessful();

        foreach ([['missing' => ['bcmath'], 'extra' => ['gmp']], ['extra' => ['gmp']], []] as $php) {
            $this->fakeHost(['php' => $php]);
            $output = $this->runCheck(['--only' => 'web']);
            $this->assertStringContainsString('[ OK ] PHP extensions on the web: all there.', $output, json_encode($php));
            $this->assertStringNotContainsString('bcmath', $output, json_encode($php));
        }
    }

    public function test_proxy_headers_warn_and_nothing_seen_becomes_configuration(): void
    {
        $this->installEnv();
        $this->fakeHost(['php' => ['proxy_headers' => ['X-Forwarded-For', 'CF-Connecting-IP'], 'peer' => '203.0.113.9']]);

        $output = $this->runCheck(['--only' => 'web']);
        $this->assertStringContainsString('[WARN] Headers that a proxy in front adds reached the site (X-Forwarded-For, CF-Connecting-IP), and TRUSTED_PROXIES is empty', $output);
        $this->assertStringContainsString('docs/installing.md, step 5, says how to tell', $output);
        $this->assertStringNotContainsString('203.0.113.9', $output);
        $this->assertSame([], config('trustedproxy.proxies'));
        $this->assertStringNotContainsString('TRUSTED_PROXIES', (string) file_get_contents($this->layout->envFile));

        config(['trustedproxy.proxies' => '198.51.100.0/24']);
        $this->assertStringContainsString('[WARN] The request reached the site from an address outside TRUSTED_PROXIES', $this->runCheck(['--only' => 'web']));

        config(['trustedproxy.proxies' => '198.51.100.0/24, 203.0.113.0/24']);
        $this->assertStringContainsString('[ OK ] The proxy in front is in TRUSTED_PROXIES.', $this->runCheck(['--only' => 'web']));

        foreach (['**', 'REMOTE_ADDR', '198.51.100.0/24,REMOTE_ADDR'] as $proxies) {
            config(['trustedproxy.proxies' => $proxies]);
            $this->assertStringContainsString('[ OK ] The proxy in front is in TRUSTED_PROXIES.', $this->runCheck(['--only' => 'web']), $proxies);
        }
        config(['trustedproxy.proxies' => '198.51.100.0/24,*']);
        $this->assertStringContainsString('[WARN] The request reached the site from an address outside TRUSTED_PROXIES', $this->runCheck(['--only' => 'web']));
        $this->fakeHost(['php' => ['proxy_headers' => ['X-Forwarded-For'], 'peer' => '10.0.0.5']]);
        config(['trustedproxy.proxies' => 'PRIVATE_SUBNETS']);
        $this->assertStringContainsString('[ OK ] The proxy in front is in TRUSTED_PROXIES.', $this->runCheck(['--only' => 'web']));
        // In IpUtils::PRIVATE_SUBNETS but not the PRIVATE_RANGES that Request trusts for the keyword.
        $this->fakeHost(['php' => ['proxy_headers' => ['X-Forwarded-For'], 'peer' => '198.18.0.1']]);
        $this->assertStringContainsString('[WARN] The request reached the site from an address outside TRUSTED_PROXIES', $this->runCheck(['--only' => 'web']));
    }

    public function test_the_parent_address_is_proved_before_it_is_trusted_with_a_verdict(): void
    {
        $this->installEnv();
        mkdir($this->layout->dataDirectory(), 0o700);

        $this->fakeHost(['parent' => 'deny']);
        $this->artisan('openpne:check', ['--only' => 'web', '--parent-url' => self::PARENT_URL, '--lang' => 'en'])
            ->expectsOutputToContain('[ OK ] From '.self::PARENT_URL.', the site\'s own files cannot be read.')
            ->assertSuccessful();

        $this->fakeHost(['parent' => 'serve']);
        $this->artisan('openpne:check', ['--only' => 'web', '--parent-url' => self::PARENT_URL, '--lang' => 'en'])
            ->expectsOutputToContain('From '.self::PARENT_URL.', files in these directories can be read: '.$this->layout->base.', '.$this->layout->storage.', '.$this->layout->dataDirectory().'.')
            ->assertFailed();

        $this->fakeHost(['parent' => 'elsewhere']);
        $this->artisan('openpne:check', ['--only' => 'web', '--parent-url' => self::PARENT_URL, '--lang' => 'en'])
            ->expectsOutputToContain('[ ?? ] '.self::PARENT_URL.' does not show the directory holding the site (404)')
            ->assertSuccessful();
        $this->assertSame([], $this->probeFiles());
    }

    public function test_the_parent_address_is_not_judged_without_its_proof(): void
    {
        $this->skipUnlessModeBitsBind();
        $this->installEnv();
        $this->fakeHost(['parent' => 'deny']);
        foreach ([$this->layout->parent(), $this->layout->base] as $unwritable) {
            chmod($unwritable, 0o555);
            try {
                $this->artisan('openpne:check', ['--only' => 'web', '--parent-url' => self::PARENT_URL, '--lang' => 'en'])
                    ->expectsOutputToContain('[ ?? ] Not checked: '.$unwritable.' cannot be written to.')
                    ->doesntExpectOutputToContain('the site\'s own files cannot be read.')
                    ->assertSuccessful();
            } finally {
                chmod($unwritable, 0o755);
            }
        }
    }

    public function test_the_probe_files_go_even_when_the_check_breaks_off(): void
    {
        $this->installEnv();
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '.php')) {
                throw new RuntimeException('broken off');
            }

            return $this->serveFile($this->layout->public.substr($request->url(), strlen(self::URL)));
        });

        try {
            Artisan::call('openpne:check', ['--only' => 'web']);
            $this->fail('The exception should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('broken off', $e->getMessage());
        }

        $this->fakeHost();
        $this->assertSame([], $this->probeFiles());
        $lock = new LockableFile($this->layout->storage.'/framework/openpne-check.lock', 'c');
        $lock->getExclusiveLock();
        $lock->close();
    }

    public function test_a_second_check_neither_cleans_nor_fetches_while_the_first_holds_the_lock(): void
    {
        $this->installEnv();
        Http::fake();
        $leftover = $this->layout->public.'/openpne-check-'.str_repeat('a', 32).'.php';
        file_put_contents($leftover, '');
        touch($leftover, time() - WebCheck::LEFTOVER_SECONDS - 60);
        $lock = new LockableFile($this->layout->storage.'/framework/openpne-check.lock', 'c');
        $lock->getExclusiveLock();

        try {
            $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
                ->expectsOutputToContain('[ ?? ] Not checked: another check of the web is running.')
                ->assertSuccessful();
        } finally {
            $lock->close();
        }

        Http::assertNothingSent();
        $this->assertFileExists($leftover);
    }

    public function test_a_lock_file_this_account_cannot_open_is_named(): void
    {
        $this->skipUnlessModeBitsBind();
        $this->installEnv();
        $lock = $this->layout->storage.'/framework/'.WebCheck::LOCK_FILE;
        touch($lock);
        chmod($lock, 0o444);

        $this->artisan('openpne:check', ['--only' => 'web', '--lang' => 'en'])
            ->expectsOutputToContain('[ ?? ] Not checked: '.$lock.' cannot be written to.')
            ->assertSuccessful();
    }

    public function test_only_leftovers_older_than_ten_minutes_are_removed(): void
    {
        $this->installEnv();
        $this->fakeHost();
        $old = $this->layout->base.'/openpne-check-'.str_repeat('b', 32).'.txt';
        $oldInParent = $this->layout->parent().'/openpne-check-'.str_repeat('e', 32).'.txt';
        $recent = $this->layout->public.'/openpne-check-'.str_repeat('c', 32).'.php';
        $foreign = $this->layout->public.'/openpne-check-notours.txt';
        foreach ([$old, $oldInParent, $recent, $foreign] as $file) {
            file_put_contents($file, '');
            touch($file, time() - WebCheck::LEFTOVER_SECONDS - 60);
        }
        touch($recent, time() - WebCheck::LEFTOVER_SECONDS + 60);

        $this->runCheck(['--only' => 'web']);

        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($oldInParent);
        $this->assertFileExists($recent);
        $this->assertFileExists($foreign);
    }

    public function test_the_php_probe_answers_only_its_token(): void
    {
        $token = bin2hex(random_bytes(16));
        $probe = $this->layout->public.'/probe.php';
        $owner = $this->layout->storage.'/framework/probe.owner';
        file_put_contents($probe, WebCheck::probeSource($token, $owner));

        [$status, $body] = $this->runProbe($probe, 'wrong');
        $this->assertSame(['404', ''], [$status, $body]);
        $this->assertFileDoesNotExist($owner);

        [$status, $body] = $this->runProbe($probe, $token);
        $answer = json_decode($body, true);
        $this->assertSame('200', $status);
        $this->assertSame($token, $answer['token']);
        $this->assertSame(PHP_VERSION, $answer['version']);
        $this->assertContains('mbstring', $answer['extensions']);
        $this->assertSame(['memory_limit', 'upload_max_filesize', 'post_max_size', 'max_execution_time', 'opcache.enable', 'opcache.file_cache'], array_keys($answer['ini']));
        $this->assertSame(defined('GD_BUNDLED') ? (bool) constant('GD_BUNDLED') : null, $answer['gd_bundled']);
        $this->assertTrue($answer['wrote']);
        $this->assertFileExists($owner);
        $this->assertTrue($answer['stores_uploads']);
        $this->assertFileDoesNotExist(sys_get_temp_dir().'/probe.owner.upload');

        $here = ['-d', 'open_basedir='.$this->layout->base, '-d', 'sys_temp_dir=/nowhere'];
        $storesUploads = fn (string ...$ini): ?bool => json_decode($this->runProbe($probe, $token, [...$here, ...$ini])[1], true)['stores_uploads'];
        $this->assertFalse($storesUploads());
        $this->assertTrue($storesUploads('-d', 'upload_tmp_dir='.$this->layout->storage));
        $inside = ['-d', 'sys_temp_dir='.$this->layout->storage];
        $this->assertTrue($storesUploads('-d', 'upload_tmp_dir='.$this->layout->base.'/none', ...$inside), 'PHP goes on to the next');
        $this->assertFalse($storesUploads('-d', 'upload_tmp_dir=/tmp'), 'where PHP puts it there, the site cannot read it');
        $this->assertNull($storesUploads('-d', 'upload_tmp_dir=/tmp', ...$inside), 'PHP may put it there, or go on to the next');
    }

    public function test_the_probe_carries_a_path_with_quotes_intact(): void
    {
        $source = WebCheck::probeSource(str_repeat('d', 32), "/tmp/it's \\ here.owner");

        $this->assertStringContainsString("\$ownerFile = '/tmp/it\\'s \\\\ here.owner';", $source);
        $this->assertStringNotContainsString('{{', $source);
    }

    // Helpers

    private function installEnv(int $mode = 0o600): void
    {
        file_put_contents($this->layout->envFile, "APP_ENV=production\n");
        chmod($this->layout->envFile, $mode);
        file_put_contents($this->layout->base.'/.htaccess', SiteLayout::DENY);
    }

    /** The SQLite pdo_sqlite runs on, null for a PHP without pdo_sqlite unless $pdo says it is there. */
    private function sqliteLibrary(?string $version, bool $extension = true, ?bool $pdo = null): void
    {
        $this->app->instance(SqliteSupport::class, new class($version, $extension, $pdo ?? $version !== null) extends SqliteSupport
        {
            public function __construct(private readonly ?string $version, private readonly bool $extension, private readonly bool $pdo) {}

            public function hasExtension(): bool
            {
                return $this->extension;
            }

            public function hasPdo(): bool
            {
                return $this->pdo;
            }

            public function libraryVersion(): ?string
            {
                return $this->version;
            }
        });
    }

    private function sqlite(): bool
    {
        return config('database.connections.'.$this->connection.'.driver') === 'sqlite';
    }

    /** An executable that leaves a mark if anything runs it. */
    private function tool(string $name): void
    {
        $path = $this->layout->base.'/tools/'.$name;
        file_put_contents($path, "#!/bin/sh\ntouch \"\$(dirname \"\$0\")/ran\"\n");
        chmod($path, 0o755);
    }

    private function useUnreachableMysql(string $password): void
    {
        config([
            'database.connections.check_mysql' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'site_db',
                'username' => 'site', 'password' => $password, 'charset' => 'utf8mb4', 'prefix' => '',
            ],
            'database.default' => 'check_mysql',
        ]);
    }

    /** @param array<string, string> $options */
    private function runCheck(array $options): string
    {
        Artisan::call('openpne:check', [...$options, '--lang' => $options['--lang'] ?? 'en']);

        return Artisan::output();
    }

    /** @return list<string> */
    private function probeFiles(): array
    {
        $found = [];
        foreach ([$this->layout->public, $this->layout->base, $this->layout->storage, $this->layout->storage.'/framework',
            $this->layout->parent(), $this->layout->dataDirectory()] as $directory) {
            foreach (glob($directory.'/openpne-check-*') ?: [] as $file) {
                $found[] = $file;
            }
        }

        return $found;
    }

    private function maintenance(bool $active): void
    {
        $mode = $this->createStub(MaintenanceMode::class);
        $mode->method('active')->willReturn($active);
        $this->app->instance(MaintenanceMode::class, $mode);
    }

    /**
     * @param  list<string>  $options
     * @return array{string, string} the status and the body
     */
    private function runProbe(string $probe, string $token, array $options = []): array
    {
        $process = new SymfonyProcess([PHP_BINARY, ...$options, '-r',
            '$_SERVER["HTTP_X_OPENPNE_CHECK"] = $argv[1]; register_shutdown_function(function () { fwrite(STDERR, (string) http_response_code()); }); include $argv[2];',
            '--', $token, $probe]);
        $process->mustRun();

        return [$process->getErrorOutput(), $process->getOutput()];
    }

    /**
     * A web server over the temporary site: `root` is what APP_URL serves (public or release), `deny`
     * whether the release's top .htaccess works (true, false, or top-only for a server that does not
     * carry it into subdirectories), `parent` what --parent-url shows.
     *
     * @param  array<string, mixed>  $host
     */
    private function fakeHost(array $host = []): void
    {
        $host += ['root' => 'public', 'deny' => true, 'status' => null, 'php' => [], 'up' => [200, '{}'], 'login' => [200, '<html></html>'], 'large' => 200, 'parent' => 'deny', 'hub' => 200, 'live' => 401];
        $layout = $this->layout;
        // Http::fake() adds to the stubs already there, the first that answers winning.
        Http::swap(new HttpFactory($this->app->make(Dispatcher::class)));

        Http::fake(function (Request $request) use ($host, $layout) {
            $url = $request->url();
            if (str_starts_with($url, 'http://127.0.0.1:7070/')) {
                return $host['hub'] === null ? (Http::failedConnection())($request) : Http::response('', $host['hub']);
            }
            if (str_starts_with($url, self::PARENT_URL.'/')) {
                $path = substr($url, strlen(self::PARENT_URL));
                $inSite = str_starts_with($path, '/site/') || str_starts_with($path, '/'.SiteLayout::DATA_DIRECTORY.'/');
                if ($host['parent'] === 'elsewhere' || ($inSite && $host['parent'] === 'deny')) {
                    return Http::response('', $host['parent'] === 'elsewhere' ? 404 : 403);
                }

                return $this->serveFile($layout->parent().$path);
            }

            $path = substr($url, strlen(self::URL));
            if ($host['status'] === 'unreachable') {
                return (Http::failedConnection())($request);
            }
            if (is_int($host['status']) && str_ends_with($path, '.txt')) {
                return Http::response('<html>elsewhere</html>', $host['status'], $host['status'] === 301 ? ['Location' => 'https://www.sns.example.com/'] : []);
            }
            if (str_starts_with($path, '/.well-known/mercure')) {
                return Http::response('', $host['live']);
            }
            if ($path === '/up') {
                return Http::response($host['up'][1], $host['up'][0]);
            }
            if ($path === '/login') {
                return Http::response($host['login'][1], $host['login'][0]);
            }
            if ($request->method() === 'POST') {
                return Http::response('', $host['large']);
            }

            if ($host['root'] === 'release') {
                if (str_starts_with($path, '/public/')) {
                    return $this->serveFile($layout->base.$path);
                }
                $nested = substr_count($path, '/') > 1;
                if ($host['deny'] === true || ($host['deny'] === 'top-only' && ! $nested)) {
                    return Http::response('', 403);
                }

                return $this->serveFile($layout->base.$path);
            }

            if (str_ends_with($path, '.php')) {
                return $this->runFakePhp($layout->public.$path, $request, $host['php']);
            }

            // public/ is the root: a path that is no file reaches the front controller's 404.
            return $this->serveFile($layout->public.$path);
        });
    }

    private function serveFile(string $path): mixed
    {
        return is_file($path) ? Http::response((string) file_get_contents($path), 200) : Http::response('', 404);
    }

    /** @param array<string, mixed>|string $php */
    private function runFakePhp(string $path, Request $request, array|string $php): mixed
    {
        $source = (string) file_get_contents($path);
        if ($php === 'source') {
            return Http::response($source, 200);
        }
        preg_match("/\\\$token = '([0-9a-f]{32})';/", $source, $token);
        preg_match("/\\\$ownerFile = '([^']+)';/", $source, $owner);
        if (($request->header(WebCheck::HEADER)[0] ?? null) !== $token[1]) {
            return Http::response('', 404);
        }

        $php += ['version' => '8.5.0', 'sapi' => 'fpm-fcgi', 'missing' => [], 'extra' => [], 'ini' => [], 'gd_bundled' => true, 'wrote' => true, 'stores_uploads' => true, 'proxy_headers' => [], 'peer' => '127.0.0.1', 'prefix' => '', 'mail_enabled' => null];
        if ($php['wrote'] === 'another user') {
            // fileowner() follows the link to root's directory, and unlink() removes the link alone.
            symlink('/', $owner[1]);
        } elseif ($php['wrote']) {
            touch($owner[1]);
        }

        return Http::response($php['prefix'].json_encode([
            'token' => $token[1],
            'version' => $php['version'],
            'mail_enabled' => $php['mail_enabled'],
            'sapi' => $php['sapi'],
            'extensions' => array_values(array_diff([...BeforeInstallCheck::EXTENSIONS, 'pdo_sqlite', 'pdo_mysql', 'bcmath', ...$php['extra']], $php['missing'])),
            'ini' => $php['ini'] + ['memory_limit' => '256M', 'upload_max_filesize' => '16M', 'post_max_size' => '32M', 'max_execution_time' => '30', 'opcache.enable' => '1', 'opcache.file_cache' => ''],
            'gd_bundled' => $php['gd_bundled'],
            'wrote' => (bool) $php['wrote'],
            'stores_uploads' => $php['stores_uploads'],
            'proxy_headers' => $php['proxy_headers'],
            'peer' => $php['peer'],
        ]), 200);
    }
}
