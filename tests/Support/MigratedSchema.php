<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use PDO;

/**
 * What the migrations leave on MySQL or MariaDB, read once in a process and put back where a test left something
 * else: running the migrations takes them ten seconds, and putting back what changed takes less than one.
 */
final class MigratedSchema
{
    private static ?self $kept = null;

    /**
     * @param  array<string, string>  $tables  name => its CREATE TABLE
     * @param  array<string, list<array<string, mixed>>>  $rows  of the tables a migration fills
     */
    private function __construct(private readonly array $tables, private readonly array $rows) {}

    public static function kept(): ?self
    {
        return self::$kept;
    }

    public static function keep(Connection $connection): void
    {
        $pdo = $connection->getPdo();
        $tables = self::tablesOf($pdo);
        $rows = [];
        foreach (array_keys($tables) as $table) {
            $rows[$table] = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
        }

        self::$kept = new self($tables, array_filter($rows));
    }

    public function putBack(Connection $connection): void
    {
        $pdo = $connection->getPdo();
        $found = self::tablesOf($pdo);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        try {
            // The counter of the next id is part of a CREATE TABLE, so a table that was written to is made anew as well.
            $changed = array_keys(array_diff_assoc($found, $this->tables));
            if ($changed !== []) {
                $pdo->exec('DROP TABLE '.implode(', ', array_map(static fn (string $table): string => "`{$table}`", $changed)));
            }
            foreach (array_diff_assoc($this->tables, $found) as $create) {
                $pdo->exec($create);
            }
            foreach (array_keys($this->tables) as $table) {
                $pdo->exec("DELETE FROM `{$table}`");
            }
            foreach ($this->rows as $table => $rows) {
                foreach ($rows as $row) {
                    $columns = implode(', ', array_map(static fn (string $column): string => "`{$column}`", array_keys($row)));
                    $pdo->prepare("INSERT INTO `{$table}` ({$columns}) VALUES (".implode(', ', array_fill(0, count($row), '?')).')')->execute(array_values($row));
                }
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** @return array<string, string> */
    public static function tablesOf(PDO $pdo): array
    {
        $tables = [];
        foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            // MySQL names the character set beside its collation or leaves it out, by how the column was made.
            $tables[$table] = preg_replace('/ CHARACTER SET \w+(?= COLLATE )/', '', $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1]);
        }

        return $tables;
    }
}
