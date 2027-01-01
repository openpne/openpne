<?php

declare(strict_types=1);

/*
 * What is in the site's database, for the script `openpne`: how many tables, how many members (0 in a site just installed), and
 * the last migration that ran ("-" for none).
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(require dirname(__DIR__, 2).'/bootstrap/app.php')->make(Kernel::class)->bootstrap();

// A MySQL user may see other databases of the server.
$tables = array_column(Schema::getTables(Schema::getCurrentSchemaName()), 'name');
// `member` is OpenPNE 3's.
$members = array_sum(array_map(fn (string $table): int => DB::table($table)->count(), array_intersect(['member', 'members'], $tables)));

echo count($tables), ' ', $members, ' ', in_array('migrations', $tables, true) ? (DB::table('migrations')->max('migration') ?? '-') : '-', "\n";
