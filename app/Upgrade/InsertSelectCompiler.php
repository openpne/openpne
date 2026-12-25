<?php

namespace App\Upgrade;

use App\Database\InstantColumns;
use App\Database\ZoneShift;
use DateTimeZone;
use LogicException;

/**
 * Compiles an UpgradeStep into the `INSERT ... SELECT` the upgrade runs: a set-based copy inside one
 * MySQL instance, source and target qualified by an optional table prefix and database.
 */
final class InsertSelectCompiler
{
    /** The years whose clock changes a time is read by; OpenPNE's first sites are of 2004. */
    private const TIMES_FROM = '2000-01-01 00:00:00';

    private const TIMES_TO = '2040-01-01 00:00:00';

    public function compile(
        UpgradeStep $step,
        string $sourcePrefix = '',
        string $targetPrefix = '',
        ?string $sourceDatabase = null,
        ?string $targetDatabase = null,
    ): string {
        if ($step->pendingTargets() !== []) {
            throw new LogicException(sprintf(
                '%s is not runnable: target columns %s have no source mapping yet.',
                $step::class,
                implode(', ', array_keys($step->pendingTargets())),
            ));
        }

        $columns = $step->columns();

        $targetColumns = implode(', ', array_map(
            static fn (string $name): string => "`{$name}`",
            array_keys($columns),
        ));

        $selectList = implode(', ', $this->expressions($step));

        $target = self::qualify($targetDatabase, $targetPrefix, $step->targetTable());

        return $this->resolve("INSERT INTO {$target} ({$targetColumns})\nSELECT {$selectList}\n".$this->fromClause($step, $sourcePrefix, $sourceDatabase), $step, $sourcePrefix, $sourceDatabase);
    }

    /**
     * The step's SELECT alone, each expression aliased to its target column. A separate string:
     * compile()'s output is hashed into the run manifest and must not change.
     */
    public function compileSelect(UpgradeStep $step, string $sourcePrefix = '', ?string $sourceDatabase = null): string
    {
        $selectList = [];
        foreach ($this->expressions($step) as $name => $sql) {
            $selectList[] = "{$sql} AS `{$name}`";
        }

        return $this->compileQuery($step, implode(', ', $selectList), '', $sourcePrefix, $sourceDatabase);
    }

    /**
     * OpenPNE 3 kept its times on its server's clock, which APP_TIMEZONE names, and the target holds them in
     * UTC (docs/internals/runtime.md, "Upgrading from OpenPNE 3"). Every step's instants are moved here, so a
     * step maps a time like any other column.
     *
     * @return array<string, string> target column => what fills it
     */
    private function expressions(UpgradeStep $step): array
    {
        $shift = ZoneShift::toUtc(new DateTimeZone(date_default_timezone_get()), self::TIMES_FROM, self::TIMES_TO);

        $expressions = [];
        foreach ($step->columns() as $name => $column) {
            $sql = $column->selectSql();
            $expressions[$name] = InstantColumns::holds($step->targetTable(), $name) && ! $shift->changesNothing()
                ? $shift->sql("({$sql})", 'mysql')
                : $sql;
        }

        return $expressions;
    }

    /** $selectList and $tail around the FROM and WHERE that compile() reads the source with. */
    public function compileQuery(UpgradeStep $step, string $selectList, string $tail = '', string $sourcePrefix = '', ?string $sourceDatabase = null): string
    {
        return $this->resolve("SELECT {$selectList}\n".$this->fromClause($step, $sourcePrefix, $sourceDatabase).$tail, $step, $sourcePrefix, $sourceDatabase);
    }

    private function fromClause(UpgradeStep $step, string $sourcePrefix, ?string $sourceDatabase): string
    {
        // The FROM table is aliased to its bare name so a step's correlated subqueries reference the
        // outer row by that name under a prefix or another database.
        $sql = 'FROM '.self::qualify($sourceDatabase, $sourcePrefix, $step->sourceTable())." AS `{$step->sourceTable()}`";

        if ($step->effectiveFilter() !== null) {
            $sql .= "\nWHERE {$step->effectiveFilter()}";
        }

        return $sql;
    }

    private function resolve(string $sql, UpgradeStep $step, string $sourcePrefix, ?string $sourceDatabase): string
    {
        $sql = $this->resolveSourceRefs($sql, $sourcePrefix, $sourceDatabase);

        if (str_contains($sql, '{{src:')) {
            throw new LogicException(sprintf('Unresolved source-table token in compiled SQL for %s: %s', $step::class, $sql));
        }

        return $sql;
    }

    /** Resolve SourceRef::table() placeholders to the prefixed / database-qualified source name. */
    public function resolveSourceRefs(string $sql, string $sourcePrefix = '', ?string $sourceDatabase = null): string
    {
        return preg_replace_callback(
            SourceRef::PATTERN,
            static fn (array $m): string => self::qualify($sourceDatabase, $sourcePrefix, $m[1]),
            $sql,
        );
    }

    /**
     * The backtick-quoted table name, database-qualified when given; public so the preflight creates
     * an ensure-exists table at exactly the name a compiled query reads.
     */
    public static function qualify(?string $database, string $prefix, string $table): string
    {
        $name = "`{$prefix}{$table}`";

        return $database !== null ? "`{$database}`.{$name}" : $name;
    }
}
