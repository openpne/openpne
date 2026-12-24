<?php

namespace App\Upgrade\Runner;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceParents;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;
use Illuminate\Support\Facades\DB;

/** Counts the rows SourceParents leaves behind, so their drop is not silent. */
final class OrphanRowPreflight
{
    public const W_ORPHAN_ROW = 'W-ORPHAN-ROW';

    private const SAMPLE = 5;

    /**
     * @param  list<UpgradeStep>  $steps
     * @param  list<string>  $readTables  source tables present and read by the run
     */
    public function inspect(array $steps, string $sourcePrefix, ?string $sourceDatabase, array $readTables): PreflightReport
    {
        // Several steps can split one table by filter; a row none of them takes is not theirs to report.
        $filters = [];
        foreach ($steps as $step) {
            if (isset(SourceParents::OF[$step->sourceTable()])) {
                $filters[$step->sourceTable()][] = $step->filter() ?? '1 = 1';
            }
        }

        $resolve = static fn (string $sql): string => (new InsertSelectCompiler)->resolveSourceRefs($sql, $sourcePrefix, $sourceDatabase);
        $warnings = [];
        foreach ($filters as $table => $scopes) {
            $from = 'FROM '.SourceRef::table($table)." AS `{$table}` WHERE NOT (".SourceParents::carried($table).')'
                .' AND (('.implode(') OR (', array_unique($scopes)).'))';
            if (array_diff(SourceRef::tablesIn($from), $readTables) !== []) {
                continue;
            }

            $rows = (int) DB::scalar($resolve("SELECT COUNT(*) {$from}"));
            if ($rows > 0) {
                $ids = array_map(
                    static fn (object $row): int => (int) $row->id,
                    DB::select($resolve("SELECT `{$table}`.`id` AS `id` {$from} ORDER BY `{$table}`.`id` LIMIT ".self::SAMPLE)),
                );
                $warnings[] = new Warning(self::W_ORPHAN_ROW, self::message($table, $rows, $ids), $rows);
            }
        }

        return new PreflightReport([], $warnings);
    }

    /** @param  list<int>  $ids */
    public static function message(string $table, int $rows, array $ids): string
    {
        $parents = implode(' or ', array_map(static fn (string $parent): string => "`{$parent}`", array_values(SourceParents::OF[$table])));

        return "source `{$table}` has {$rows} row(s) whose {$parents} row is gone (e.g. ids ".implode(', ', $ids).') — nothing for them to belong to, so not migrated. If the site showed what they belong to, the dump is incomplete: restore the whole one first.';
    }
}
