<?php

namespace Tests\Feature\Console;

use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\FakesDatabaseServer;
use Tests\Support\PassportTestKeys;
use Tests\TestCase;

class InstallCommandTest extends TestCase
{
    use FakesDatabaseServer;
    use RefreshDatabase;

    private string|false $lang;

    private string $testConnection;

    protected function setUp(): void
    {
        parent::setUp();

        // A refusal is in the shell's language, which a developer's machine may set to Japanese.
        $this->lang = getenv('LANG');
        putenv('LANG=en_US.UTF-8');
        $this->testConnection = (string) config('database.default');
    }

    protected function tearDown(): void
    {
        putenv($this->lang === false ? 'LANG' : "LANG={$this->lang}");
        // RefreshDatabase rolls back the default connection as it then stands, and migrates afresh where that one is outside its transaction.
        config(['database.default' => $this->testConnection]);

        parent::tearDown();
    }

    public function test_it_seeds_a_fresh_site_and_names_the_next_step(): void
    {
        $this->artisan('openpne:install')
            ->expectsOutputToContain('openpne:admin:invite')
            ->assertSuccessful();

        foreach (['profiles', 'navigations', 'gadgets', 'banners'] as $table) {
            $this->assertTrue(DB::table($table)->exists(), "{$table} is seeded");
        }
    }

    public function test_a_large_site_starts_with_talks_that_notify_of_mentions_only(): void
    {
        $this->artisan('openpne:install', ['--large' => true])->assertSuccessful();

        $this->assertSame('mentions', $this->talkDefault());
        $this->artisan('openpne:install')->assertSuccessful();
        $this->assertSame('mentions', $this->talkDefault(), 'a later run keeps it');
    }

    public function test_large_changes_nothing_on_a_site_with_members_and_says_so(): void
    {
        $this->artisan('openpne:install')->assertSuccessful();
        Member::factory()->create();

        $this->artisan('openpne:install', ['--large' => true])
            ->expectsOutputToContain('--large changed nothing')
            ->assertSuccessful();

        $this->assertSame('all', $this->talkDefault());
    }

    private function talkDefault(): ?string
    {
        return DB::table('sns_settings')->where('key', SnsSettingKey::GroupTalkNotifyDefault->value)->value('value');
    }

    public function test_a_second_run_succeeds_without_adding_rows(): void
    {
        $this->artisan('openpne:install')->assertSuccessful();
        $navigations = DB::table('navigations')->count();

        $this->artisan('openpne:install')
            ->expectsOutputToContain('already initialised')
            ->assertSuccessful();

        $this->assertSame($navigations, DB::table('navigations')->count());
    }

    public function test_it_makes_the_keys_ai_apps_sign_in_with_once(): void
    {
        $dir = $this->keysIn(sys_get_temp_dir().'/openpne-install-keys-'.bin2hex(random_bytes(6)));
        mkdir($dir);
        PassportTestKeys::shortByDefault();

        $this->artisan('openpne:install')->assertSuccessful();
        $made = (string) file_get_contents($dir.'/oauth-private.key');
        $this->assertStringContainsString('PRIVATE KEY', $made);

        $this->artisan('openpne:install')->doesntExpectOutputToContain('already exist')->assertSuccessful();
        $this->assertStringEqualsFile($dir.'/oauth-private.key', $made);
    }

    public function test_a_host_that_cannot_make_the_keys_is_installed_without_them(): void
    {
        putenv('LANG=en_US.UTF-8');
        $this->keysIn(sys_get_temp_dir().'/openpne-install-keys-none');
        PassportTestKeys::shortByDefault();

        $this->artisan('openpne:install')
            ->expectsOutputToContain('The keys an AI app signs in with could not be made')
            ->expectsOutputToContain('OpenPNE is installed.')
            ->assertSuccessful();
    }

    public function test_a_host_with_a_function_of_the_keys_switched_off_is_installed_without_them(): void
    {
        $dir = sys_get_temp_dir().'/openpne-install-'.bin2hex(random_bytes(6));
        mkdir($dir.'/framework/views', recursive: true);
        touch($dir.'/site.sqlite');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($dir));
        $process = new Process([PHP_BINARY, '-d', 'disable_functions=openssl_pkey_new', 'artisan', 'openpne:install'], base_path(), [
            'LANG' => 'en_US.UTF-8', 'LARAVEL_STORAGE_PATH' => $dir, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $dir.'/site.sqlite', 'DB_URL' => '',
        ]);
        $process->setTimeout(120)->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('could not be made', $process->getOutput());
    }

    public function test_keys_it_cannot_use_are_left_to_the_check(): void
    {
        $dir = $this->keysIn(sys_get_temp_dir().'/openpne-install-keys-'.bin2hex(random_bytes(6)));
        mkdir($dir);
        file_put_contents($dir.'/oauth-private.key', 'half of a pair');

        $this->artisan('openpne:install')->doesntExpectOutputToContain('--force')->assertSuccessful();
        $this->assertStringEqualsFile($dir.'/oauth-private.key', 'half of a pair');
    }

    private function keysIn(string $dir): string
    {
        $before = Passport::$keyPath;
        $this->beforeApplicationDestroyed(function () use ($dir, $before): void {
            Passport::$keyPath = $before;
            File::deleteDirectory($dir);
        });
        Passport::loadKeysFrom($dir);

        return $dir;
    }

    /** @return array<string, array{string, string}> */
    public static function refusedServers(): array
    {
        return [
            'MariaDB below the floor' => ['10.6.28-MariaDB-ubu2204', 'The database server is MariaDB 10.6.28, and OpenPNE runs on MariaDB 10.11 or later only.'],
            'MySQL below the floor' => ['8.0.16', 'The database server is MySQL 8.0.16, and OpenPNE runs on MySQL 8.0.17 or later only. Change the DB_ settings in '],
            'MySQL below the floor, what to change to' => ['8.0.16', ' to SQLite, MySQL 8.0.17 or later, or MariaDB 10.11 or later, then run this command again.'],
            'MariaDB, which takes the mariadb driver' => ['11.4.13-MariaDB-ubu2404', 'The database server is MariaDB 11.4.13. Set DB_CONNECTION=mariadb in '],
            'MySQL, which takes the mysql driver' => ['8.4.13', 'The database server is MySQL 8.4.13. Set DB_CONNECTION=mysql in '],
        ];
    }

    #[DataProvider('refusedServers')]
    public function test_a_server_setup_refuses_stops_it_before_any_table(string $version, string $said): void
    {
        config([
            'database.connections.install_empty' => [...config('database.connections.sqlite'), 'url' => null, 'database' => ':memory:'],
            'database.default' => 'install_empty',
        ]);
        $this->fakeDatabaseServer($version);

        $this->artisan('openpne:install')->expectsOutputToContain($said)->assertFailed();

        $this->assertSame([], Schema::connection('install_empty')->getTableListing());
    }

    /** @return array<string, array{string, string}> */
    public static function urlOverrides(): array
    {
        return [
            'DB_CONNECTION is the server\'s, DB_URL is not' => ['mariadb', 'DB_CONNECTION=mariadb in %s matches it, but DB_URL there names the mysql driver, which overrides DB_CONNECTION. Begin DB_URL with mariadb://'],
            'neither is the server\'s' => ['mysql', 'Set DB_CONNECTION=mariadb in %s, then'],
        ];
    }

    #[DataProvider('urlOverrides')]
    public function test_both_the_driver_db_connection_names_and_the_one_db_url_sets_are_weighed(string $configured, string $said): void
    {
        config([
            'database.connections.install_url' => [...config('database.connections.'.$configured), 'url' => 'mysql://root@127.0.0.1:1/site_db'],
            'database.default' => 'install_url',
        ]);
        $this->fakeDatabaseServer('11.4.13-MariaDB-ubu2404');

        $this->artisan('openpne:install')->expectsOutputToContain(sprintf($said, $this->app->environmentFilePath()))->assertFailed();
    }

    public function test_a_db_url_naming_sqlite_under_a_mysql_connection_is_refused(): void
    {
        config([
            'database.connections.install_url' => [...config('database.connections.mysql'), 'url' => 'sqlite:///:memory:'],
            'database.default' => 'install_url',
        ]);

        $this->artisan('openpne:install')->expectsOutputToContain('DB_URL there names the sqlite driver')->assertFailed();

        $this->assertSame([], Schema::connection('install_url')->getTableListing());
    }

    public function test_a_missing_database_named_in_db_url_is_made(): void
    {
        $test = DB::connection()->getConfig();
        if (! in_array($test['driver'], ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs the MySQL or MariaDB test connection.');
        }
        $database = $test['database'].'_install_url';
        config(['database.connections.install_server' => [...$test, 'name' => 'install_server', 'url' => null, 'database' => null]]);
        $server = DB::connection('install_server');
        $server->statement("DROP DATABASE IF EXISTS `{$database}`");
        $login = rawurlencode((string) $test['username']).':'.rawurlencode((string) $test['password']);
        config([
            'database.connections.install_url' => [...config('database.connections.'.$test['driver']), 'url' => "{$test['driver']}://{$login}@{$test['host']}:{$test['port']}/{$database}"],
            'database.default' => 'install_url',
        ]);

        try {
            $this->artisan('openpne:install')->assertSuccessful();

            foreach (['navigations', 'gadgets', 'profiles'] as $table) {
                $this->assertTrue($server->table("{$database}.{$table}")->exists(), $table);
            }
        } finally {
            $server->statement("DROP DATABASE IF EXISTS `{$database}`");
            DB::purge('install_url');
            DB::purge('install_server');
        }
    }

    public function test_a_sqlite_file_named_in_db_url_is_seeded_whole_with_the_cache_in_it(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'openpne-install-');
        config([
            'database.connections.install_url' => [...config('database.connections.sqlite'), 'url' => 'sqlite:///'.$path, 'synchronous' => 'OFF'],
            'database.default' => 'install_url',
            'cache.default' => 'database',
        ]);
        Cache::purge('database');

        try {
            $this->artisan('openpne:install')->assertSuccessful();

            foreach (['navigations', 'gadgets', 'profiles'] as $table) {
                $this->assertTrue(DB::connection('install_url')->table($table)->exists(), $table);
            }
        } finally {
            Cache::purge('database');
            DB::purge('install_url');
            @unlink($path);
        }
    }

    public function test_a_refusal_is_in_the_shells_language_else_the_sites(): void
    {
        config([
            'database.connections.install_empty' => [...config('database.connections.sqlite'), 'url' => null, 'database' => ':memory:'],
            'database.default' => 'install_empty',
        ]);
        $this->fakeDatabaseServer('11.4.13-MariaDB-ubu2404');

        putenv('LANG=ja_JP.UTF-8');
        config(['app.locale' => 'en']);
        $this->artisan('openpne:install')->expectsOutputToContain('データベースのサーバーは MariaDB 11.4.13 です。')->assertFailed();

        putenv('LANG=C.UTF-8');
        config(['app.locale' => 'ja']);
        $this->artisan('openpne:install')->expectsOutputToContain('データベースのサーバーは MariaDB 11.4.13 です。')->assertFailed();

        config(['app.locale' => 'en']);
        $this->artisan('openpne:install')->expectsOutputToContain('The database server is MariaDB 11.4.13.')->assertFailed();
    }

    public function test_a_server_that_does_not_answer_is_left_to_migrate_to_report(): void
    {
        config([
            'database.connections.install_unreachable' => [...config('database.connections.mysql'), 'url' => null, 'host' => '127.0.0.1', 'port' => 1, 'database' => 'site_db'],
            'database.default' => 'install_unreachable',
        ]);

        $this->expectException(QueryException::class);
        $this->artisan('openpne:install')->run();
    }

    public function test_a_sqlite_file_that_is_missing_is_still_made_by_migrate(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'openpne-install-');
        unlink($path);
        config([
            'database.connections.install_file' => [...config('database.connections.sqlite'), 'url' => null, 'database' => $path, 'synchronous' => 'OFF'],
            'database.default' => 'install_file',
        ]);

        try {
            $this->artisan('openpne:install')->assertSuccessful();

            $this->assertTrue(DB::connection('install_file')->table('navigations')->exists());
        } finally {
            DB::purge('install_file');
            @unlink($path);
        }
    }

    /** @return array<string, array{bool}> */
    public static function databasePresence(): array
    {
        return ['a database made for it' => [true], 'no database yet' => [false]];
    }

    #[DataProvider('databasePresence')]
    public function test_the_other_drivers_connection_to_the_test_server_is_refused_before_anything_is_made(bool $made): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs the MySQL or MariaDB test connection.');
        }
        $database = DB::connection()->getDatabaseName().'_install';
        // A session of its own, as DDL would commit the test's transaction.
        config(['database.connections.install_server' => [...DB::connection()->getConfig(), 'name' => 'install_server', 'url' => null, 'database' => null]]);
        $server = DB::connection('install_server');
        $server->statement("DROP DATABASE IF EXISTS `{$database}`");
        if ($made) {
            $server->statement("CREATE DATABASE `{$database}`");
        }
        config([
            'database.connections.install_other' => [...config('database.connections.'.($driver === 'mysql' ? 'mariadb' : 'mysql')), 'url' => null, 'database' => $database],
            'database.default' => 'install_other',
        ]);

        try {
            $this->artisan('openpne:install')
                ->expectsOutputToContain("Set DB_CONNECTION={$driver} in ".$this->app->environmentFilePath())
                ->assertFailed();

            $this->assertSame(0, (int) $server->scalar('select count(*) from information_schema.TABLES where TABLE_SCHEMA = ?', [$database]));
            $this->assertSame($made, (int) $server->scalar('select count(*) from information_schema.SCHEMATA where SCHEMA_NAME = ?', [$database]) === 1);
        } finally {
            $server->statement("DROP DATABASE IF EXISTS `{$database}`");
            DB::purge('install_other');
            DB::purge('install_server');
        }
    }
}
