<?php

declare(strict_types=1);

// Two rows in every table of the site in the current directory, whatever its release: a migration
// that only works on an empty table (a column that must have a value and has no default, an index
// that is unique) fails on them. The values fit the columns and mean nothing.
//
//   php fill-tables.php   (release-archive.sh update runs it)

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const ROWS = 2;
// What the application itself runs on: a row that means nothing would be run, or read as a setting.
const LEFT_ALONE = ['migrations', 'jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks', 'sessions', 'sns_settings', 'sqlite_sequence'];

$site = getcwd();
require "$site/vendor/autoload.php";
(require "$site/bootstrap/app.php")->make(Kernel::class)->bootstrap();

$value = static function (array $column, int $row): int|float|string {
    $type = strtolower($column['type_name']);
    if (preg_match("/^enum\('([^']*)'/", $column['type'], $enum)) {
        return $enum[1];
    }

    return match (true) {
        str_contains($type, 'bool'), $column['type'] === 'tinyint(1)' => 0,
        str_contains($type, 'int') => $row,
        in_array($type, ['decimal', 'numeric', 'float', 'double', 'real'], true) => 0,
        $type === 'json' => '[]',
        str_contains($type, 'datetime'), str_contains($type, 'timestamp') => '2026-01-0'.$row.' 00:00:00',
        $type === 'date' => '2026-01-0'.$row,
        $type === 'time' => '00:00:00',
        $type === 'year' => 2026,
        // The number first, so that a short column does not cut it off.
        default => substr($row.'-filled', 0, preg_match('/\((\d+)\)/', $column['type'], $size) ? (int) $size[1] : 255),
    };
};

$fill = static function (string $table) use ($value): void {
    $parents = [];
    foreach (Schema::getForeignKeys($table) as $key) {
        if (count($key['columns']) === 1) {
            $parents[$key['columns'][0]] = [$key['foreign_table'], $key['foreign_columns'][0]];
        }
    }
    for ($row = 1; $row <= ROWS; $row++) {
        $values = $named = [];
        foreach (Schema::getColumns($table) as $column) {
            if ($column['auto_increment'] || $column['generation'] !== null) {
                continue;
            }
            if (isset($parents[$column['name']])) {
                [$parent, $id] = $parents[$column['name']];
                // Two members of one row are two different members, and no row is its own parent.
                $nth = $row - 1 + ($named[$parent] = ($named[$parent] ?? -1) + 1);
                $values[$column['name']] = $parent === $table ? null : DB::table($parent)->orderByDesc($id)->skip($nth % ROWS)->value($id);
            } elseif ($column['default'] === null || strtolower((string) $column['default']) === 'null') {
                $values[$column['name']] = $value($column, $row);
            }
        }
        DB::table($table)->insert($values);
    }
};

$tables = array_values(array_diff(Schema::getTableListing(DB::connection()->getDriverName() === 'sqlite' ? null : DB::getDatabaseName(), false), LEFT_ALONE));
// A table waits for the ones its foreign keys name.
do {
    $waiting = $reasons = [];
    foreach ($tables as $table) {
        try {
            DB::transaction(fn () => $fill($table));
        } catch (QueryException $e) {
            $waiting[] = $table;
            $reasons[] = "$table: ".$e->getMessage();
        }
    }
    $done = count($waiting) === count($tables);
    $tables = $waiting;
} while ($tables !== [] && ! $done);

if ($tables !== []) {
    fwrite(STDERR, "::error::fill-tables.php could not fill:\n".implode("\n", $reasons)."\n");
    exit(1);
}
echo 'fill-tables: '.ROWS." rows in every table\n";
