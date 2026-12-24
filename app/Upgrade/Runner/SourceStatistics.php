<?php

namespace App\Upgrade\Runner;

use App\Upgrade\InsertSelectCompiler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Right after a dump is restored InnoDB may still count a full table as empty, and plans a lookup into it
 * as a scan: the checks then take hours in place of seconds. A long query on the table also holds back the
 * recount that would mend it, so it is asked for here, before the first one. Sampling 20 pages an index,
 * it takes a moment on a table of any size.
 */
final class SourceStatistics
{
    /** A smaller table is read in full soon enough. */
    private const ROWS = 1000;

    /**
     * @param  list<string>  $tables
     * @return list<string> the tables recounted
     */
    public function refresh(string $sourcePrefix, ?string $sourceDatabase, array $tables): array
    {
        $refreshed = [];
        foreach ($tables as $table) {
            $name = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, $table);
            if ((int) DB::scalar("select count(*) from (select 1 from {$name} limit ".self::ROWS.') `probe`') < self::ROWS) {
                continue;
            }

            try {
                DB::select("analyze no_write_to_binlog table {$name}");
                $refreshed[] = $table;
            } catch (QueryException) {
                // An account that may only read the source may not recount it; the run is slower, not wrong.
            }
        }

        return $refreshed;
    }
}
