<?php

declare(strict_types=1);

/*
 * What is in the site's database, for the script `openpne`: how many tables, how many members (0 in a site just installed), and
 * the last migration that ran ("-" for none). With the argument `options`, the option file MySQL's tools connect by.
 */

use App\Setup\MysqlOptionFile;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(require dirname(__DIR__, 2).'/bootstrap/app.php')->make(Kernel::class)->bootstrap();

if (($argv[1] ?? '') === 'options') {
    echo MysqlOptionFile::contents(config('database.connections.'.config('database.default')), '/usr/bin/mariadb-dump');
    exit;
}

try {
    // A MySQL user may see other databases of the server.
    $tables = array_column(Schema::getTables(Schema::getCurrentSchemaName()), 'name');
    // `member` is OpenPNE 3's.
    $members = array_sum(array_map(fn (string $table): int => DB::table($table)->count(), array_intersect(['member', 'members'], $tables)));

    echo count($tables), ' ', $members, ' ', in_array('migrations', $tables, true) ? (DB::table('migrations')->max('migration') ?? '-') : '-', "\n";
} catch (Throwable $e) {
    // Left to the framework, it is printed like an answer, and the command ends with 0.
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
