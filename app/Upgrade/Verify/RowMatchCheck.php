<?php

namespace App\Upgrade\Verify;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\RowMatch;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\UpgradeStep;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Every row a step's mapping gives the live source must be in the target with the same values. One
 * direction is enough: the step's row count, checked beside this, fails on a target row with no source.
 */
final class RowMatchCheck
{
    public const CHANGED_SINCE = 'a row changed here or in OpenPNE 3 since the upgrade ran differs the same way';

    private const SAMPLE = 5;

    public function __construct(private readonly InsertSelectCompiler $compiler) {}

    /**
     * @param  list<UpgradeStep>  $steps
     * @param  list<string>  $absent  optional plugin tables the source lacks
     * @param  Closure(string, bool, string): void  $record
     */
    public function verify(array $steps, RunOptions $options, array $absent, Closure $record): void
    {
        foreach ($steps as $step) {
            $match = $step->rowMatch();
            if ($match === null || $step->pendingTargets() !== [] || array_intersect($step->readSourceTables(), $absent) !== []) {
                continue;
            }

            $this->compare($step, $match, $options, $record);
        }
    }

    /** @param  Closure(string, bool, string): void  $record */
    private function compare(UpgradeStep $step, RowMatch $match, RunOptions $options, Closure $record): void
    {
        $columns = $step->columns();
        $compared = [...$match->keys, ...$match->values];
        $select = implode(', ', array_map(static fn (string $name): string => $columns[$name]->selectSql()." AS `{$name}`", $compared));
        $same = [
            ...array_map(static fn (string $name): string => "`t`.`{$name}` = `s`.`{$name}`", $match->keys),
            ...array_map(static fn (string $name): string => self::bytes("`t`.`{$name}`").' <=> '.self::bytes("`s`.`{$name}`"), $match->values),
        ];
        $from = $this->compiler->resolveSourceRefs(
            'FROM ('.$this->compiler->compileQuery($step, $select, '', $options->sourcePrefix, $options->sourceDatabase).') AS `s`'
            ." WHERE NOT EXISTS (SELECT 1 FROM `{$step->targetTable()}` AS `t` WHERE ".implode(' AND ', $same).')'
            .($match->where !== null ? " AND ({$match->where})" : ''),
            $options->sourcePrefix,
            $options->sourceDatabase,
        );
        $keys = implode(', ', array_map(static fn (string $key): string => "`s`.`{$key}`", $match->keys));

        if ($match->same !== null) {
            // Each column by name: MySQL before 8.0.22 prepares `s`.* and then cannot find the ORDER BY's column.
            $all = implode(', ', array_map(static fn (string $name): string => "`s`.`{$name}`", $compared));
            $rows = array_values(array_filter(DB::select("SELECT {$all} {$from} ORDER BY {$keys}"), function (object $row) use ($step, $match): bool {
                $target = DB::table($step->targetTable())->where(array_intersect_key((array) $row, array_flip($match->keys)))->first();

                return $target === null || ! ($match->same)($row, $target);
            }));
            $differing = count($rows);
        } else {
            $differing = (int) DB::scalar("SELECT COUNT(*) {$from}");
            $rows = $differing === 0 ? [] : DB::select("SELECT {$keys} {$from} ORDER BY {$keys} LIMIT ".self::SAMPLE);
        }

        $name = 'rows:'.class_basename($step);
        if ($differing === 0) {
            $record($name, true, 'every row holds the '.implode(', ', $compared).' OpenPNE 3 gives it');

            return;
        }

        // Only the keys: a setting's value can be a page of operator HTML.
        $named = implode('; ', array_map(
            static fn (object $row): string => implode(' ', array_map(static fn (string $key): string => "{$key}={$row->{$key}}", $match->keys)),
            $rows,
        ));

        $record($name, false, "{$differing} row(s) are not in {$step->targetTable()} with the ".implode(', ', $compared)
            .' OpenPNE 3 gives them ('.($differing > count($rows) ? 'e.g. ' : '').$named.') — '.self::CHANGED_SINCE);
    }

    private static function bytes(string $sql): string
    {
        return "CAST(CONVERT({$sql} USING utf8mb4) AS BINARY)";
    }
}
