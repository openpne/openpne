<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Console\Commands\SetupCommand;
use App\Models\Member;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** DatabaseMigrations rather than RefreshDatabase: MySQL's DDL would commit the test's transaction. */
class DropAdminUsersTablesTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = '2026_12_06_000001_drop_admin_users_tables.php';

    private const TABLES = ['admin_users', 'admin_sessions', 'admin_password_setup_tokens'];

    public function test_the_tables_go_with_their_rows_and_the_members_stay(): void
    {
        $member = Member::factory()->create();
        $this->rollBack();
        $admin = DB::table('admin_users')->insertGetId(['username' => 'root', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('admin_password_setup_tokens')->insert(['admin_user_id' => $admin, 'token' => str_repeat('a', 64), 'expires_at' => time() + 60, 'created_at' => now()]);
        DB::table('admin_sessions')->insert(['id' => 's', 'user_id' => $admin, 'payload' => '', 'last_activity' => time()]);

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertSame([$member->getKey()], DB::table('members')->pluck('id')->all());
    }

    public function test_a_site_that_held_administrators_and_no_member_stays_one_through_a_rollback_of_the_drop(): void
    {
        $this->migrateBefore();
        DB::table('admin_users')->insert(['username' => 'root', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue(SetupCommand::holdsSiteIn(DB::connection()));

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertTrue(SetupCommand::holdsSiteIn(DB::connection()));

        $this->rollBack();
        $this->assertFalse(DB::table('admin_users')->exists());
        $this->assertTrue(SetupCommand::holdsSiteIn(DB::connection()));

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertTrue(SetupCommand::holdsSiteIn(DB::connection()));
    }

    public function test_a_fresh_install_is_no_site_however_its_migrations_were_batched(): void
    {
        $this->assertFalse(SetupCommand::holdsSiteIn(DB::connection()), 'one batch');

        $this->artisan('migrate:fresh', ['--step' => true, '--force' => true])->assertSuccessful();
        $this->assertFalse(SetupCommand::holdsSiteIn(DB::connection()), 'a batch each');

        $this->migrateBefore();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertFalse(SetupCommand::holdsSiteIn(DB::connection()), 'split around the drop');

        $this->rollBack();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertFalse(SetupCommand::holdsSiteIn(DB::connection()), 'the drop rolled back and run again');
    }

    public function test_tables_already_gone_are_no_error(): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION);

        $migration->up();

        $this->assertFalse(Schema::hasTable('admin_users'));
    }

    public function test_rolling_back_brings_back_the_shape_the_earlier_migrations_built(): void
    {
        $this->migrateBefore();
        $built = $this->shape();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->rollBack();

        $this->assertSame($built, $this->shape());
    }

    /** A fresh database migrated up to, not including, the drop. */
    private function migrateBefore(): void
    {
        $earlier = array_values(array_filter(
            glob(database_path('migrations/*.php')),
            fn (string $path) => strcmp(basename($path), self::MIGRATION) < 0,
        ));
        Artisan::call('migrate:fresh', ['--path' => $earlier, '--realpath' => true, '--force' => true]);
    }

    private function rollBack(): void
    {
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/'.self::MIGRATION, '--force' => true])->assertSuccessful();
    }

    /**
     * Columns by name: SQLite appends a column added later where MySQL honours after().
     *
     * @return array<string, array<string, mixed>>
     */
    private function shape(): array
    {
        $shape = [];
        foreach (self::TABLES as $table) {
            $shape[$table] = [
                'columns' => collect(Schema::getColumns($table))->keyBy('name')->sortKeys()->all(),
                'indexes' => collect(Schema::getIndexes($table))->keyBy('name')->sortKeys()->all(),
                'foreign_keys' => Schema::getForeignKeys($table),
            ];
        }

        return $shape;
    }
}
