<?php

namespace Tests\Feature\Upgrade;

use App\Upgrade\ActiveMember;
use App\Upgrade\SourceParents;
use App\Upgrade\SourceSchema;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\TestCase;

/**
 * A test that runs upgrade SQL over the OpenPNE 3 source DDL: MySQL only, and sourceTables() are
 * created from that DDL before each method and dropped after it. Creating them is DDL that commits,
 * so the targets are migrated once per worker rather than wrapped in RefreshDatabase's transaction.
 * The tables a step reads to see that a row's parents are there (SourceParents, and `member` for a
 * post's author) are created with them.
 */
abstract class UpgradeSqlTestCase extends TestCase
{
    use MigratesUpgradeTargetsOnce;

    /**
     * @return list<string> the tables setUp and tearDown drop, in creation order; createSourceTables()
     *                      builds each from the OpenPNE 3 DDL without its foreign keys unless overridden
     */
    protected function sourceTables(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        $this->skipBeforeBootUnlessOn(['mysql'], 'Upgrade SQL tests run on MySQL.');

        parent::setUp();

        $this->dropSourceTables();
        $this->createSourceTables();
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            $this->dropSourceTables();
        }

        parent::tearDown();
    }

    protected function createSourceTables(): void
    {
        foreach ($this->createdSourceTables() as $table) {
            DB::statement(SourceSchema::default()->createStatement($table, withoutForeignKeys: true));
        }
    }

    protected function dropSourceTables(): void
    {
        foreach (array_reverse($this->createdSourceTables()) as $table) {
            DB::statement("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    /** Fills the tables sourceTables() does not list with the parent and author rows the seeded ones name, for a test about something else. */
    protected function seedReferencedRows(): void
    {
        $own = $this->sourceTables();
        $this->withSqlMode('NO_AUTO_VALUE_ON_ZERO', function () use ($own): void {
            // Twice, as a parent added late has a parent of its own.
            foreach ([...$this->createdSourceTables(), ...$this->createdSourceTables()] as $table) {
                foreach (array_diff(self::referencedTables($table), $own) as $column => $parent) {
                    // Every other column takes its type's empty value; `file`.`name` is unique.
                    [$columns, $values] = $parent === 'file' ? ['`id`, `name`', "`{$column}`, `{$column}`"] : ['`id`', "`{$column}`"];
                    DB::statement("INSERT IGNORE INTO `{$parent}` ({$columns}) SELECT DISTINCT {$values} FROM `{$table}` WHERE `{$column}` IS NOT NULL");
                }
            }
        });
    }

    /** Runs $callback under another sql_mode, for a row the strict one of the app would refuse. */
    protected function withSqlMode(string $mode, callable $callback): void
    {
        $previous = DB::scalar('SELECT @@sql_mode');
        DB::statement('SET sql_mode = ?', [$mode]);
        try {
            $callback();
        } finally {
            DB::statement('SET sql_mode = ?', [$previous]);
        }
    }

    /** @return list<string> */
    private function createdSourceTables(): array
    {
        $tables = $this->sourceTables();
        for ($i = 0; $i < count($tables); $i++) {
            $tables = array_values(array_unique([...$tables, ...array_values(self::referencedTables($tables[$i]))]));
        }

        return $tables;
    }

    /** @return array<string, string> column => the table whose id it names */
    private static function referencedTables(string $table): array
    {
        $author = isset(ActiveMember::references()["{$table}.member_id"]['missingAuthor']) ? ['member_id' => 'member'] : [];

        return $author + (SourceParents::OF[$table] ?? []);
    }
}
