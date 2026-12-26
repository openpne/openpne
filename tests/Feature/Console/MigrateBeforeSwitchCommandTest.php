<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Database\NeedsTheSiteDown;
use App\Database\RunsAfterTheSwitch;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrateBeforeSwitchCommandTest extends TestCase
{
    // Not RefreshDatabase: the DDL commits on MySQL.
    use DatabaseMigrations;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/migrate-before-switch-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->app->make('migrator')->path($this->directory);
        $this->beforeApplicationDestroyed(function (): void {
            Schema::dropIfExists('switch_new');
            Schema::dropIfExists('switch_old');
            File::deleteDirectory($this->directory);
        });
        Schema::create('switch_old', fn ($table) => $table->id());
    }

    public function test_what_the_last_release_uses_goes_only_with_the_migrate_after_the_switch(): void
    {
        $this->write('2999_01_01_000001_drop', RunsAfterTheSwitch::class, "Schema::drop('switch_old');");
        $this->write('2999_01_01_000002_add', null, "Schema::create('switch_new', fn (\$table) => \$table->id());");

        $this->artisan('openpne:migrate-before-switch')->expectsOutputToContain('2999_01_01_000001_drop')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('switch_new'));
        $this->assertTrue(Schema::hasTable('switch_old'));

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('switch_old'));
    }

    public function test_an_update_that_needs_the_site_down_is_refused_whole(): void
    {
        $this->write('2999_01_01_000001_add', null, "Schema::create('switch_new', fn (\$table) => \$table->id());");
        $this->write('2999_01_01_000002_turn', NeedsTheSiteDown::class, '');

        $this->artisan('openpne:migrate-before-switch')->expectsOutputToContain('2999_01_01_000002_turn')->assertFailed();
        $this->assertFalse(Schema::hasTable('switch_new'));
    }

    public function test_a_migration_from_before_the_marks_is_refused_by_name(): void
    {
        DB::table('migrations')->where('migration', '2026_12_25_000001_drop_parent_id_from_group_categories')->delete();

        $this->artisan('openpne:migrate-before-switch')->expectsOutputToContain('2026_12_25_000001_drop_parent_id_from_group_categories')->assertFailed();
    }

    public function test_the_check_changes_nothing(): void
    {
        $this->write('2999_01_01_000001_add', null, "Schema::create('switch_new', fn (\$table) => \$table->id());");

        $this->artisan('openpne:migrate-before-switch', ['--check' => true])->expectsOutputToContain('2999_01_01_000001_add')->assertSuccessful();
        $this->assertFalse(Schema::hasTable('switch_new'));
    }

    public function test_a_mark_on_a_named_class_counts(): void
    {
        file_put_contents($this->directory.'/2999_01_01_000001_drop_switch_old.php', "<?php\nclass DropSwitchOld extends Illuminate\\Database\\Migrations\\Migration implements \\".RunsAfterTheSwitch::class." { public function up(): void { Illuminate\\Support\\Facades\\Schema::drop('switch_old'); } }\n");

        $this->artisan('openpne:migrate-before-switch')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('switch_old'));
    }

    public function test_a_migration_that_migrate_skips_does_not_count(): void
    {
        $this->write('2999_01_01_000001_turn', NeedsTheSiteDown::class, '', 'public function shouldRun(): bool { return false; }');

        $this->artisan('openpne:migrate-before-switch')->assertSuccessful();
    }

    public function test_a_new_release_without_the_sites_sqlite_file_is_told_to_name_it(): void
    {
        config(['database.connections.switch_missing' => ['driver' => 'sqlite', 'database' => $this->directory.'/none.sqlite', 'prefix' => '']]);
        $default = config('database.default');
        DB::setDefaultConnection('switch_missing');
        try {
            $this->artisan('openpne:migrate-before-switch')->expectsOutputToContain('DB_DATABASE=')->assertFailed();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    private function write(string $name, ?string $mark, string $up, string $more = ''): void
    {
        $implements = $mark === null ? '' : ' implements \\'.$mark;
        file_put_contents("{$this->directory}/{$name}.php", "<?php\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Illuminate\\Database\\Migrations\\Migration{$implements} { {$more} public function up(): void { {$up} } };\n");
    }
}
