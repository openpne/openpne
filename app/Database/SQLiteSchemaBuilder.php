<?php

namespace App\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\SQLiteBuilder;
use LogicException;

class SQLiteSchemaBuilder extends SQLiteBuilder
{
    /**
     * Laravel's table rebuild runs inside one Blueprint, resets sqlite_sequence to the highest id left and drops the table's triggers, so both are put back here, before the caller's next insert (docs/internals/runtime.md, "Row ids" and "Triggers").
     * Put back in `finally`: a rebuild that commits before a later statement of the same Blueprint fails has already lost them.
     */
    protected function build(Blueprint $blueprint)
    {
        if ($this->connection->pretending()) {
            parent::build($blueprint);

            return;
        }

        // Resolved as the grammar resolves it, so a schema-qualified or prefixed table is the one read here.
        [$schema, $table] = $this->parseSchemaAndTable($blueprint->getTable(), withDefaultSchema: true);
        $table = $this->connection->getTablePrefix().$table;

        // Blueprint::build() is this and the loop below; the statements are compiled once, as compiling adds commands to the Blueprint.
        $statements = $blueprint->toSql();
        $triggers = $this->rebuilds($statements) ? $this->triggers($schema, $table) : [];
        $this->refuseUnsafeRebuild($blueprint, $statements, $schema, $table, $triggers);
        $before = $this->highWaterMark($schema, $table);

        $this->atOnce($statements, function () use ($statements, $before, $blueprint, $schema, $table, $triggers): void {
            try {
                foreach ($statements as $statement) {
                    if (preg_match('/^alter table \S*__temp__\S* rename to /', $statement) === 1) {
                        $this->renameUnchecked($statement);
                    } else {
                        $this->connection->statement($statement);
                    }
                }
            } finally {
                if ($before !== null) {
                    $this->restore($schema, $this->currentName($blueprint, $schema, $table), $before);
                }
                $this->restoreTriggers($schema, $table, $triggers);
            }
        });
    }

    /**
     * All of a Blueprint or nothing: a rebuild that is cut off would leave a copy the next run stops at, and between its last two steps no table at all.
     * The pragma among a rebuild's own statements does nothing inside a transaction, so the foreign keys are turned off before it opens.
     *
     * @param  list<string>  $statements
     */
    private function atOnce(array $statements, Closure $build): void
    {
        if ($this->connection->transactionLevel() > 0) {
            $build();

            return;
        }

        $foreignKeys = $this->rebuilds($statements) && $this->connection->scalar('PRAGMA foreign_keys');
        if ($foreignKeys) {
            $this->connection->statement('PRAGMA foreign_keys = 0');
        }

        try {
            $this->connection->transaction($build);
        } finally {
            if ($foreignKeys) {
                $this->connection->statement('PRAGMA foreign_keys = 1');
            }
        }
    }

    /**
     * The rebuild's last step. The table is dropped at that moment, so SQLite, which checks every trigger at a rename, would refuse it for a trigger elsewhere that names the table, with the rows left under the temporary name.
     */
    private function renameUnchecked(string $statement): void
    {
        $legacy = (int) $this->connection->scalar('PRAGMA legacy_alter_table');
        $this->connection->statement('PRAGMA legacy_alter_table = 1');

        try {
            $this->connection->statement($statement);
        } finally {
            $this->connection->statement("PRAGMA legacy_alter_table = {$legacy}");
        }
    }

    /** @param  list<string>  $statements */
    private function rebuilds(array $statements): bool
    {
        foreach ($statements as $statement) {
            if (preg_match('/^create table \S*__temp__/', $statement) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $statements
     * @param  array<string, string>  $triggers
     */
    private function refuseUnsafeRebuild(Blueprint $blueprint, array $statements, string $schema, string $table, array $triggers): void
    {
        if (! $this->rebuilds($statements)) {
            return;
        }

        if ($this->connection->transactionLevel() > 0 && $this->connection->scalar('PRAGMA foreign_keys') && $this->isReferenced($statements, $schema, $table)) {
            throw new LogicException("SQLite rebuilds {$table} for this change, and inside a transaction foreign keys stay on, so the rebuild would delete or clear the rows that refer to it. Turn them off before the transaction opens.");
        }

        // A trigger's stored text names its table bare, and the table and its columns as they were called when the text was read.
        if ($triggers !== [] && ($schema !== 'main' || collect($blueprint->getCommands())->whereIn('name', ['rename', 'renameColumn'])->isNotEmpty())) {
            throw new LogicException("SQLite rebuilds {$table} for this change, which drops its triggers, and they cannot be put back under another name. Rename the table or column in a Schema::table() of its own.");
        }
    }

    /**
     * Whether another table has a foreign key to this one, or the rebuilt table has one to itself.
     *
     * @param  list<string>  $statements
     */
    private function isReferenced(array $statements, string $schema, string $table): bool
    {
        foreach ($statements as $statement) {
            if (preg_match('/^create table \S*__temp__/', $statement) === 1 && stripos($statement, 'references '.$this->grammar->wrap($table)) !== false) {
                return true;
            }
        }

        return (bool) $this->connection->scalar("select exists (select 1 from {$this->grammar->wrap($schema)}.sqlite_master as m, pragma_foreign_key_list(m.name) as f where m.type = 'table' and m.name <> ? collate nocase and f.\"table\" = ? collate nocase)", [$table, $table]);
    }

    /** @param  array<string, string>  $triggers */
    private function restoreTriggers(string $schema, string $table, array $triggers): void
    {
        // A failure between the rebuild's DROP TABLE and its rename leaves no table to put them on.
        if ($triggers === [] || $this->tableSql($schema, $table) === null) {
            return;
        }

        foreach (array_diff_key($triggers, $this->triggers($schema, $table)) as $sql) {
            $this->connection->unprepared($sql);
        }
    }

    /** @return array<string, string> name => CREATE TRIGGER statement */
    private function triggers(string $schema, string $table): array
    {
        $rows = $this->connection->select("select name, sql from {$this->grammar->wrap($schema)}.sqlite_master where type = 'trigger' and tbl_name = ? collate nocase order by rowid", [$table]);

        return array_column($rows, 'sql', 'name');
    }

    /** True when the CREATE TABLE statement has the keyword itself, not a string, identifier or comment spelling it. */
    public static function autoIncrements(string $createTable): bool
    {
        $code = preg_replace('/\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^\]]*\]|--[^\n]*|\/\*.*?(?:\*\/|$)/s', ' ', $createTable);

        return preg_match('/\bautoincrement\b/i', (string) $code) === 1;
    }

    /** A failure can stop the Blueprint before its first rename, and a later rename always fails, as Laravel compiles each one from the original name. */
    private function currentName(Blueprint $blueprint, string $schema, string $table): string
    {
        if ($this->tableSql($schema, $table) !== null) {
            return $table;
        }

        foreach ($blueprint->getCommands() as $command) {
            if ($command->name === 'rename') {
                return $this->connection->getTablePrefix().$command->to;
            }
        }

        return $table;
    }

    private function tableSql(string $schema, string $table): ?string
    {
        $sql = $this->connection->scalar("select sql from {$this->grammar->wrap($schema)}.sqlite_master where type = 'table' and name = ?", [$table]);

        return is_string($sql) ? $sql : null;
    }

    private function restore(string $schema, string $table, int $before): void
    {
        $sql = $this->tableSql($schema, $table);

        // A table that no longer numbers its rows must not gain a sqlite_sequence row.
        if ($sql === null || ! self::autoIncrements($sql)) {
            return;
        }

        $now = $this->highWaterMark($schema, $table);
        if ($now !== null && $now >= $before) {
            return;
        }

        $sequence = $this->grammar->wrap($schema).'.sqlite_sequence';

        // sqlite_sequence has no unique key on name, so no upsert.
        $this->connection->delete("delete from {$sequence} where name = ?", [$table]);
        $this->connection->insert("insert into {$sequence} (name, seq) values (?, ?)", [$table, $before]);
    }

    private function highWaterMark(string $schema, string $table): ?int
    {
        $schema = $this->grammar->wrap($schema);

        if (! $this->connection->scalar("select count(*) from {$schema}.sqlite_master where type = 'table' and name = 'sqlite_sequence'")) {
            return null;
        }

        $seq = $this->connection->scalar("select max(seq) from {$schema}.sqlite_sequence where name = ? collate nocase", [$table]);

        return $seq === null ? null : (int) $seq;
    }
}
