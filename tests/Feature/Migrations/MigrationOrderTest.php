<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Database\RunsAfterTheSwitch;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesFromACopy;
use Tests\TestCase;

/**
 * An update with the site open runs the marked migrations last, those of a release that was skipped too
 * (docs/internals/runtime.md, "Updating an open site"). So one without a mark may not count on an earlier marked one.
 */
class MigrationOrderTest extends TestCase
{
    // Not RefreshDatabase: the DDL commits on MySQL.
    use MigratesFromACopy;

    public function test_the_marked_migrations_can_all_run_last(): void
    {
        $marked = $others = [];
        foreach (glob(database_path('migrations/*.php')) ?: [] as $path) {
            if ((require $path) instanceof RunsAfterTheSwitch) {
                $marked[] = $path;
            } else {
                $others[] = $path;
            }
        }
        if ($marked === []) {
            $this->markTestSkipped('No migration is marked.');
        }

        $inOrder = $this->schema();
        Schema::dropAllTables();
        $migrator = $this->app->make(Migrator::class);
        $migrator->getRepository()->createRepository();
        $migrator->run($others);
        $migrator->run($marked);

        $this->assertSame($inOrder, $this->schema());
    }

    public function test_every_migration_can_be_taken_back(): void
    {
        $inOrder = $this->schema();
        $this->assertSame(0, Artisan::call('migrate:reset', ['--force' => true]), Artisan::output());
        $this->assertSame(['migrations'], array_keys($this->schema()));

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertSame($inOrder, $this->schema());
    }

    /** @return array<string, array<string, list<mixed>>> */
    private function schema(): array
    {
        $schema = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
            // The two orders add the columns in another order too.
            $schema[$table] = [
                'columns' => collect(Schema::getColumns($table))->sortBy('name')->values()->all(),
                'foreign keys' => collect(Schema::getForeignKeys($table))->sortBy(fn (array $key): string => implode(' ', $key['columns']))->values()->all(),
                'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values()->all(),
            ];
        }
        ksort($schema);

        return $schema;
    }
}
