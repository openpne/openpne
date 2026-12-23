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
        $compared = [...$match->ids, ...$match->names, ...$match->values];
        $select = implode(', ', array_map(static fn (string $name): string => $columns[$name]->selectSql()." AS `{$name}`", $compared));
        $same = [
            ...array_map(static fn (string $name): string => "`t`.`{$name}` = `s`.`{$name}`", $match->ids),
            ...array_map(static fn (string $name): string => self::bytes("`t`.`{$name}`").' <=> '.self::bytes("`s`.`{$name}`"), [...$match->names, ...$match->values]),
        ];
        $from = 'FROM ('.$this->compiler->compileQuery($step, $select, '', $options->sourcePrefix, $options->sourceDatabase).') AS `s`'
            ." WHERE NOT EXISTS (SELECT 1 FROM `{$step->targetTable()}` AS `t` WHERE ".implode(' AND ', $same).')'
            .($match->where !== null ? " AND ({$match->where})" : '');

        $name = 'rows:'.class_basename($step);
        $differing = (int) DB::scalar("SELECT COUNT(*) {$from}");
        if ($differing === 0) {
            $record($name, true, 'every row holds the '.implode(', ', $compared).' OpenPNE 3 gives it');

            return;
        }

        $keys = [...$match->ids, ...$match->names];
        $list = implode(', ', array_map(static fn (string $key): string => "`s`.`{$key}`", $keys));
        // Only the identifying columns: a setting's value can be a page of operator HTML.
        $sample = array_map(
            static fn (object $row): string => implode(' ', array_map(static fn (string $key): string => "{$key}={$row->{$key}}", $keys)),
            DB::select("SELECT {$list} {$from} ORDER BY {$list} LIMIT ".self::SAMPLE),
        );

        $record($name, false, "{$differing} row(s) are not in {$step->targetTable()} with the ".implode(', ', $compared)
            .' OpenPNE 3 gives them (e.g. '.implode('; ', $sample).') — '.self::CHANGED_SINCE);
    }

    private static function bytes(string $sql): string
    {
        return "CAST(CONVERT({$sql} USING utf8mb4) AS BINARY)";
    }
}
