<?php

namespace Tests\Feature\Console;

use App\Database\StoredTimeConversion;
use App\Database\TimesToUtc;
use App\Features\Reactions\ReactionVocabulary;
use App\Files\DbBlobFileStorage;
use App\Models\File;
use App\Models\Member;
use App\Models\SiteReaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\FakesDatabaseServer;
use Tests\TestCase;

/**
 * The copy runs from the app's own connection, so the mysql and mariadb CI lanes exercise server →
 * SQLite, and SQLite → server where a test copies back, while the sqlite lane covers SQLite → SQLite.
 * The tests that need a hand-built schema stand up both sides themselves.
 */
class CopyDatabaseTest extends TestCase
{
    use FakesDatabaseServer;
    use RefreshDatabase;

    /** @var list<array{0: string, 1: string}> connection name, database file */
    private array $temporary = [];

    /** @var array<string, string> connection name => database */
    private array $temporaryServer = [];

    protected function tearDown(): void
    {
        foreach ($this->temporary as [$connection, $path]) {
            DB::purge($connection);
            @unlink($path);
        }

        foreach ($this->temporaryServer as $connection => $database) {
            DB::purge($connection);
            DB::connection('copy_admin')->statement("drop database if exists `{$database}`");
        }

        DB::purge('copy_admin');

        parent::tearDown();
    }

    public function test_it_copies_every_row_including_blob_bytes(): void
    {
        // Everything mysqldump would have to escape and SQLite would read differently.
        $name = "It's a \\test\nmember 日本語";
        $bytes = "\x89PNG\r\n\x1a\n\x00".random_bytes(4096);

        $member = Member::factory()->create(['name' => $name]);
        $file = File::factory()->create(['byte_size' => strlen($bytes)]);
        app(DbBlobFileStorage::class)->writeStream($file, $this->stream($bytes));

        $this->temporaryConnection('copy_target');

        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();

        $target = DB::connection('copy_target');

        $this->assertSame($name, $target->table('members')->where('id', $member->id)->value('name'));
        $this->assertSame(
            $bytes,
            (string) $target->table('file_bin')->where('file_id', $file->id)->value('bin'),
            'The BLOB must arrive byte-for-byte — the failure mysqldump --hex-blob produces silently.',
        );
    }

    public function test_the_copied_ids_do_not_collide_with_what_the_target_writes_next(): void
    {
        $member = Member::factory()->create();

        $this->temporaryConnection('copy_target');

        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();

        // Rows arrive with their source ids, so the target's auto-increment has to resume above them
        // rather than from wherever an empty table would have started.
        $this->assertGreaterThan($member->id, $this->insertMember('copy_target'));
    }

    public function test_times_part_of_the_way_to_utc_are_not_copied(): void
    {
        $this->temporaryConnection('copy_target');
        DB::table(StoredTimeConversion::PROGRESS)->updateOrInsert(['table_name' => 'diaries', 'column_name' => 'created_at'], ['zone' => 'Asia/Tokyo', 'state' => 'in_utc']);
        DB::table('migrations')->where('migration', TimesToUtc::MIGRATION)->delete();

        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])
            ->expectsOutputToContain('Finish `php artisan migrate` there first')
            ->assertFailed();
    }

    /** @return array<string, array{bool}> */
    public static function deletions(): array
    {
        return ['the latest row deleted' => [false], 'every row deleted' => [true]];
    }

    #[DataProvider('deletions')]
    public function test_the_target_does_not_hand_out_a_deleted_rows_id(bool $everyRow): void
    {
        $kept = Member::factory()->create();
        $deleted = Member::factory()->create();
        DB::table('members')->whereIn('id', $everyRow ? [$kept->id, $deleted->id] : [$deleted->id])->delete();

        $this->temporaryConnection('copy_target');

        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();

        $this->assertGreaterThan($deleted->id, $this->insertMember('copy_target'));
    }

    /**
     * The source's own rows stand for a MySQL or MariaDB site, which hands a date back as `Y-m-d`, and on the
     * sqlite lane for a SQLite site copied before dates were normalised.
     */
    public function test_a_date_arrives_on_sqlite_in_the_form_eloquent_writes_there_and_goes_back_unchanged(): void
    {
        foreach (['2026-12-09', '2026-12-10 00:00:00'] as $number => $stored) {
            DB::table('home_issues')->insert([
                'number' => $number + 1,
                'issue_date' => $stored,
                'window_start' => '2026-12-01 06:00:00',
                'published_at' => '2026-12-01 06:00:00',
            ]);
        }

        $this->temporaryConnection('copy_target');

        $this->assertSame(0, Artisan::call('openpne:copy-database', ['--to' => 'copy_target']), Artisan::output());

        $written = DB::connection('copy_target')->getQueryGrammar()->getDateFormat();
        $this->assertSame(
            [CarbonImmutable::parse('2026-12-09')->format($written), CarbonImmutable::parse('2026-12-10')->format($written)],
            DB::connection('copy_target')->table('home_issues')->orderBy('number')->pluck('issue_date')->all(),
        );

        $server = DB::connection()->getDriverName() !== 'sqlite';
        $server ? $this->emptyServerDatabase('copy_back') : $this->temporaryConnection('copy_back');

        $this->assertSame(0, Artisan::call('openpne:copy-database', ['--from' => 'copy_target', '--to' => 'copy_back']), Artisan::output());

        $this->assertSame(
            $server ? ['2026-12-09', '2026-12-10'] : ['2026-12-09 00:00:00', '2026-12-10 00:00:00'],
            DB::connection('copy_back')->table('home_issues')->orderBy('number')->pluck('issue_date')->all(),
        );
    }

    public function test_another_database_on_the_same_server_is_not_taken_for_the_targets_tables(): void
    {
        $this->requireServer();

        $this->emptyServerDatabase('copy_neighbour');
        DB::connection('copy_neighbour')->statement('create table neighbour_only (id int primary key)');

        $this->temporaryConnection('copy_target');
        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();

        // Only the target side is asserted: a table only the source lists draws a warning, not a refusal.
        $this->emptyServerDatabase('copy_back');
        $this->assertSame(0, Artisan::call('openpne:copy-database', ['--from' => 'copy_target', '--to' => 'copy_back']), Artisan::output());
    }

    public function test_a_date_is_told_by_the_columns_type_and_not_by_its_name_or_its_value(): void
    {
        // A text column holding a date's shape is what a custom profile date is.
        $source = $this->handBuiltSchema('copy_source', ['events' => 'id integer primary key, kept date, note text']);
        $this->handBuiltSchema('copy_target', ['events' => 'id integer primary key, kept date, note text']);

        $source->table('events')->insert(['id' => 1, 'kept' => '2026-12-09', 'note' => '2026-12-09']);

        $this->artisan('openpne:copy-database', ['--from' => 'copy_source', '--to' => 'copy_target'])->assertSuccessful();

        $this->assertSame(
            ['kept' => '2026-12-09 00:00:00', 'note' => '2026-12-09'],
            (array) DB::connection('copy_target')->table('events')->select('kept', 'note')->first(),
        );
    }

    /** The ids and dates of a site on a server survive a copy to SQLite and back, which is also the way between two servers. */
    public function test_a_server_gets_back_what_it_gave_and_does_not_reuse_a_deleted_id(): void
    {
        $this->requireServer();

        $name = "It's a \\test\nmember 日本語 🍣 ";
        $bytes = random_bytes(4096);
        $member = Member::factory()->create(['name' => $name]);
        $file = File::factory()->create(['byte_size' => strlen($bytes)]);
        app(DbBlobFileStorage::class)->writeStream($file, $this->stream($bytes));
        $deleted = Member::factory()->create();
        DB::table('members')->where('id', $deleted->id)->delete();

        $this->temporaryConnection('copy_target');
        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();
        $this->emptyServerDatabase('copy_back');
        $this->assertSame(0, Artisan::call('openpne:copy-database', ['--from' => 'copy_target', '--to' => 'copy_back']), Artisan::output());

        $back = DB::connection('copy_back');
        $this->assertEquals(DB::table('members')->find($member->id), $back->table('members')->find($member->id));
        $this->assertSame($bytes, $back->table('file_bin')->where('file_id', $file->id)->value('bin'));
        $this->assertGreaterThan($deleted->id, $this->insertMember('copy_back'));
    }

    public function test_files_larger_together_than_one_packet_reach_a_server(): void
    {
        $this->requireServer();

        $this->temporaryConnection('copy_target');
        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();

        $source = DB::connection('copy_target');
        $packet = (int) DB::scalar('select @@max_allowed_packet');
        $size = 3 * 1024 * 1024;
        $files = intdiv($packet, $size) + 1;

        if ($files > 25) {
            $this->markTestSkipped('The server takes a packet too large to fill in a test.');
        }

        foreach (range(1, $files) as $id) {
            $source->table('files')->insert(['id' => $id, 'name' => "large-{$id}", 'type' => 'image/png', 'byte_size' => $size, 'created_at' => now(), 'updated_at' => now()]);
            $source->table('file_bin')->insert(['file_id' => $id, 'bin' => str_repeat(chr($id), $size), 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->emptyServerDatabase('copy_back');
        $this->assertSame(0, Artisan::call('openpne:copy-database', ['--from' => 'copy_target', '--to' => 'copy_back']), Artisan::output());
        $this->assertSame($files, DB::connection('copy_back')->table('file_bin')->whereRaw('length(bin) = ?', [$size])->count());
    }

    public function test_it_refuses_a_driver_it_does_not_copy_before_touching_it(): void
    {
        config(['database.connections.copy_target' => ['driver' => 'pgsql', 'host' => '203.0.113.1', 'database' => 'openpne']]);

        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])
            ->expectsOutputToContain('[copy_target] uses the [pgsql] driver; only SQLite, MySQL and MariaDB are supported.')
            ->assertFailed();
    }

    #[TestWith(['mysql', '10.11.19-MariaDB-ubu2204', 'is MariaDB 10.11.19, which needs a connection of the [mariadb] driver.'])]
    #[TestWith(['mariadb', '8.4.7', 'is MySQL 8.4.7, which needs a connection of the [mysql] driver.'])]
    public function test_it_refuses_a_connection_whose_driver_is_not_its_servers_on_either_side(string $driver, string $version, string $refusal): void
    {
        $this->temporaryConnection('copy_file');
        $this->unreachableConnection('copy_server', $driver);
        $this->fakeDatabaseServer($version, 'copy_server');

        foreach ([['--from' => 'copy_file', '--to' => 'copy_server'], ['--from' => 'copy_server', '--to' => 'copy_file']] as $sides) {
            $this->artisan('openpne:copy-database', $sides)->expectsOutputToContain('[copy_server] '.$refusal)->assertFailed();
        }

        $this->assertFalse(DB::connection('copy_file')->getSchemaBuilder()->hasTable('migrations'));
    }

    /** @return array<string, array{string, string, string}> */
    public static function serversBelowTheFloor(): array
    {
        return [
            'MySQL' => ['mysql', '8.0.16', 'is MySQL 8.0.16, and OpenPNE runs on MySQL 8.0.17 or later only.'],
            'MariaDB' => ['mariadb', '10.6.23-MariaDB', 'is MariaDB 10.6.23, and OpenPNE runs on MariaDB 10.11 or later only.'],
        ];
    }

    #[DataProvider('serversBelowTheFloor')]
    public function test_a_server_below_the_floor_is_refused_as_the_target_and_as_a_source_that_does_not_open(string $driver, string $version, string $refusal): void
    {
        $this->temporaryConnection('copy_file');
        $this->unreachableConnection('copy_server', $driver);
        $this->fakeDatabaseServer($version, 'copy_server');

        foreach ([['--from' => 'copy_file', '--to' => 'copy_server'], ['--from' => 'copy_server', '--to' => 'copy_file']] as $sides) {
            $this->artisan('openpne:copy-database', $sides)->expectsOutputToContain('[copy_server] '.$refusal)->assertFailed();
        }
    }

    public function test_a_site_whose_settings_open_a_server_below_the_floor_can_be_copied_off_it(): void
    {
        $this->requireServer();
        $this->temporaryConnection('copy_target');
        $member = Member::factory()->create();
        $this->fakeDatabaseServer(DB::connection()->getDriverName() === 'mariadb' ? '10.6.23-MariaDB' : '8.0.16', (string) config('database.default'));

        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();

        $this->assertTrue(DB::connection('copy_target')->table('members')->where('id', $member->getKey())->exists());
    }

    public function test_the_reactions_the_migration_wrote_on_the_target_give_way_to_the_sites(): void
    {
        SiteReaction::query()->where('name', ReactionVocabulary::LIKE)->update(['is_enabled' => false]);
        $word = SiteReaction::factory()->create();

        $this->temporaryConnection('copy_target');
        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();

        $copied = DB::connection('copy_target')->table('site_reactions')->orderBy('id');
        $this->assertSame(SiteReaction::query()->orderBy('id')->pluck('name', 'id')->all(), $copied->pluck('name', 'id')->all());
        $this->assertSame($word->name, $copied->where('id', $word->id)->value('name'));
        $this->assertSame(0, (int) DB::connection('copy_target')->table('site_reactions')->where('name', ReactionVocabulary::LIKE)->value('is_enabled'));
    }

    public function test_it_refuses_a_target_that_already_holds_rows(): void
    {
        Member::factory()->create();

        $this->temporaryConnection('copy_target');

        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])->assertSuccessful();

        $this->artisan('openpne:copy-database', ['--to' => 'copy_target'])
            ->expectsOutputToContain('already holds rows')
            ->assertFailed();
    }

    public function test_a_file_named_beside_the_sites_database_url_is_the_one_opened(): void
    {
        $source = $this->handBuiltSchema('copy_source');
        $source->table('things')->insert(['id' => 1, 'label' => 'kept']);
        $target = $this->handBuiltSchema('copy_target');

        // Every connection in config/database.php reads the one DB_URL.
        $url = 'mysql://root@127.0.0.1:1/openpne';
        config(['database.connections.copy_source.url' => $url, 'database.connections.copy_target.url' => $url]);

        $this->artisan('openpne:copy-database', ['--from' => 'copy_source', '--to' => 'copy_target'])->assertSuccessful();

        $this->assertSame('kept', $target->table('things')->where('id', 1)->value('label'));
    }

    public function test_the_database_named_replaces_the_one_in_the_url_of_the_connections_own_kind(): void
    {
        $source = $this->handBuiltSchema('copy_source');
        $source->table('things')->insert(['id' => 1, 'label' => 'kept']);
        $target = $this->handBuiltSchema('copy_target');
        $path = config('database.connections.copy_target.database');
        config(['database.connections.copy_target.url' => 'sqlite:////nowhere/site.sqlite']);

        $this->artisan('openpne:copy-database', ['--from' => 'copy_source', '--to' => 'copy_target', '--to-database' => $path])->assertSuccessful();

        $this->assertSame('kept', $target->table('things')->where('id', 1)->value('label'));
    }

    public function test_it_refuses_to_copy_a_database_onto_itself(): void
    {
        $this->artisan('openpne:copy-database', ['--to' => config('database.default')])
            ->expectsOutputToContain('resolve to the same database')
            ->assertFailed();
    }

    public function test_it_reports_source_tables_the_schema_does_not_define_and_copies_the_rest(): void
    {
        // What an OpenPNE 3 upgrade leaves behind in the same database.
        $source = $this->handBuiltSchema('copy_source', ['member' => 'id integer primary key, nickname text']);
        $target = $this->handBuiltSchema('copy_target');

        $source->table('things')->insert(['id' => 1, 'label' => 'kept']);
        $source->table('member')->insert(['id' => 1, 'nickname' => 'left behind']);

        $this->artisan('openpne:copy-database', ['--from' => 'copy_source', '--to' => 'copy_target'])
            ->expectsOutputToContain('exist only on [copy_source]')
            ->expectsOutputToContain('member')
            ->assertSuccessful();

        $this->assertSame('kept', $target->table('things')->where('id', 1)->value('label'));
    }

    public function test_it_refuses_a_target_table_the_source_does_not_have(): void
    {
        $this->handBuiltSchema('copy_source');
        $target = $this->handBuiltSchema('copy_target', ['custom_audit' => 'id integer primary key, note text']);
        $target->table('custom_audit')->insert(['id' => 1, 'note' => 'not from the source']);

        // A table the copy never writes: an emptiness check restricted to the copied tables would
        // pass here.
        $this->artisan('openpne:copy-database', ['--from' => 'copy_source', '--to' => 'copy_target'])
            ->expectsOutputToContain('does not have: custom_audit')
            ->assertFailed();

        $this->assertSame(1, $target->table('custom_audit')->count(), 'It must refuse before touching the target.');
    }

    public function test_it_refuses_a_column_only_one_side_has(): void
    {
        $this->handBuiltSchema('copy_source', ['things' => 'id integer primary key, label text, custom text']);
        $this->handBuiltSchema('copy_target');

        $this->artisan('openpne:copy-database', ['--from' => 'copy_source', '--to' => 'copy_target'])
            ->expectsOutputToContain('only on copy_source: custom')
            ->assertFailed();

        $this->handBuiltSchema('copy_source2');
        $this->handBuiltSchema('copy_target2', ['things' => 'id integer primary key, label text, extra text']);

        $this->artisan('openpne:copy-database', ['--from' => 'copy_source2', '--to' => 'copy_target2'])
            ->expectsOutputToContain('only on copy_target2: extra')
            ->assertFailed();
    }

    /**
     * Both sides must agree on `migrations`, so the fixture always holds it.
     *
     * @param  array<string, string>  $tables  name => column DDL
     */
    private function handBuiltSchema(string $connection, array $tables = []): Connection
    {
        $this->temporaryConnection($connection);
        $database = DB::connection($connection);

        $database->statement('create table migrations (id integer primary key, migration text, batch integer)');
        $database->table('migrations')->insert(['id' => 1, 'migration' => '0001_01_01_000000_create_things', 'batch' => 1]);

        foreach (['things' => 'id integer primary key, label text', ...$tables] as $table => $columns) {
            $database->statement("create table {$table} ({$columns})");
        }

        return $database;
    }

    private function insertMember(string $connection): int
    {
        return (int) DB::connection($connection)->table('members')->insertGetId([
            'name' => 'after the copy',
            'email' => 'after-the-copy@example.test',
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function requireServer(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('Needs a MySQL or MariaDB server.');
        }
    }

    private function unreachableConnection(string $name, string $driver): void
    {
        config(["database.connections.{$name}" => [...config("database.connections.{$driver}"), 'url' => null, 'host' => '127.0.0.1', 'port' => 1]]);
    }

    /** The scratch file is removed in tearDown. */
    private function temporaryConnection(string $name): void
    {
        $path = tempnam(sys_get_temp_dir(), 'openpne-copy-');
        $this->temporary[] = [$name, $path];

        config(["database.connections.{$name}" => [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
            // The file goes with the test, so nothing is waited for to reach the disk.
            'synchronous' => 'OFF',
        ]]);

        DB::purge($name);
    }

    /**
     * Created over a connection of its own, since DDL on the default one would commit the test's
     * transaction; dropped in tearDown.
     */
    private function emptyServerDatabase(string $name): void
    {
        $default = config('database.connections.'.config('database.default'));
        config(['database.connections.copy_admin' => $default]);

        $database = $default['database'].'_'.$name;
        $this->temporaryServer[$name] = $database;
        DB::connection('copy_admin')->statement("drop database if exists `{$database}`");
        DB::connection('copy_admin')->statement("create database `{$database}`");

        config(["database.connections.{$name}" => ['database' => $database] + $default]);
        DB::purge($name);
    }

    /** @return resource */
    private function stream(string $bytes)
    {
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
