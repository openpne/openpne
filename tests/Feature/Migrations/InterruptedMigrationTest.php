<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * A host's time limit or a lost connection cuts `migrate` off after any statement, and no engine here takes
 * back the ones before it (docs/internals/runtime.md, "Migrations and maintenance mode"). So each migration is cut
 * after each of its statements and run again. The tables are empty: what a migration does to rows needs a test of its own.
 *
 * SQLite takes a Blueprint back whole, so what is left of one between its statements shows on MySQL alone.
 */
class InterruptedMigrationTest extends TestCase
{
    // Not RefreshDatabase: the DDL commits on MySQL.
    use DatabaseMigrations;

    /** Those up to this one were released before the test was written, and a released migration is not edited. It may move up at a release, which only saves time. */
    private const RELEASED = '2026_12_24_000006_create_polls_tables';

    /** Cut off in TimesToUtcTest, with rows to move: it runs a statement a table and changes no schema. */
    private const CUT_OFF_ELSEWHERE = '2026_12_27_000001_store_times_in_utc';

    private int $statements = 0;

    private ?int $cutAfter = null;

    public function test_a_migration_cut_off_after_any_statement_can_be_run_again(): void
    {
        Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
            if (preg_match('/^\s*(?:select|pragma|set|show)\b/i', $query->sql) === 1) {
                return;
            }
            if (++$this->statements === $this->cutAfter) {
                throw new RuntimeException('cut off');
            }
        });

        $migrations = $this->unreleased();
        $this->assertNotSame([], $migrations);
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $failures = [];
        foreach ($migrations as $name => $migration) {
            try {
                $this->migrateOnce($migration, null);
            } catch (Throwable $e) {
                // Its down() leaves what up() makes.
                $failures[] = "{$name}, run again over itself: {$e->getMessage()}";
                break;
            }
            if ($name === self::CUT_OFF_ELSEWHERE) {
                continue;
            }
            $statements = $this->statements;
            $whole = $this->schema();

            for ($cutAfter = 1; $cutAfter <= $statements; $cutAfter++) {
                $migration->down();
                // The cut after the last one comes before the migration is recorded. SQLite would take that statement back.
                $this->migrateOnce($migration, $cutAfter === $statements ? null : $cutAfter);
                try {
                    $this->migrateOnce($migration, null);
                    $failure = $this->schema() === $whole ? null : 'it ends with another schema';
                } catch (Throwable $e) {
                    $failure = $e->getMessage();
                }
                if ($failure !== null) {
                    // What a second run could not finish cannot be rolled back to try the next cut either.
                    $failures[] = "{$name}, cut off after statement {$cutAfter} of {$statements} and run again: {$failure}";
                    break 2;
                }
            }
        }

        $this->assertSame([], $failures, 'Have each step look first whether it is done: Schema::hasColumn() before a column, Schema::hasIndex() before an index, each in a Schema::table() of its own, and Schema::dropIfExists() before the Schema::create() of a new table.');
    }

    private function migrateOnce(Migration $migration, ?int $cutAfter): void
    {
        $this->statements = 0;
        $this->cutAfter = $cutAfter;
        try {
            $migration->up();
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'cut off') {
                throw $e;
            }
        } finally {
            $this->cutAfter = null;
        }
    }

    /** @return array<string, Migration> by name, in the order they run in */
    private function unreleased(): array
    {
        $migrations = [];
        foreach (glob(database_path('migrations/*.php')) ?: [] as $path) {
            $name = basename($path, '.php');
            if (strcmp($name, self::RELEASED) <= 0) {
                continue;
            }
            $migration = require $path;
            // A site's own may have no way back, and then cannot be tried twice.
            if (method_exists($migration, 'down')) {
                $migrations[$name] = $migration;
            }
        }
        ksort($migrations);

        return $migrations;
    }

    /** @return array<string, array<string, list<mixed>>> */
    private function schema(): array
    {
        $schema = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
            // A rebuild on SQLite lists the keys and the indexes in another order.
            $schema[$table] = [
                'columns' => Schema::getColumns($table),
                'foreign keys' => collect(Schema::getForeignKeys($table))->sortBy(fn (array $key): string => implode(' ', $key['columns']))->values()->all(),
                'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values()->all(),
            ];
        }
        ksort($schema);

        return $schema;
    }
}
