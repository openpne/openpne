<?php

declare(strict_types=1);

/*
 * What is in the site's database, for the script `openpne`: how many tables, how many members (0 in a site just installed), and
 * the last migration that ran ("-" for none). For MySQL's tools, with an argument:
 *   options       the option file they connect by
 *   name          the name of the database
 *   server        whose server it is, MySQL or MariaDB: a copy from one does not go into the other
 *   fits <copy>   ends with 1 when the copy has a statement that the server would refuse for its length
 */

use App\Setup\MysqlOptionFile;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pdo\Mysql;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(require dirname(__DIR__, 2).'/bootstrap/app.php')->make(Kernel::class)->bootstrap();

try {
    // As the application connects, DB_URL included.
    $connection = DB::connection()->getConfig();
    $options = function () use ($connection): string {
        $ca = $connection['options'][Mysql::ATTR_SSL_CA] ?? null;

        return MysqlOptionFile::contents($connection, '/usr/bin/mariadb-dump')
            .($ca === null ? '' : 'ssl-ca='.MysqlOptionFile::quote($ca)."\nssl-verify-server-cert=1\n");
    };
    $fits = function (string $file): bool {
        $room = (int) DB::scalar('select @@max_allowed_packet');
        for ($copy = fopen($file, 'r'); ($line = fgets($copy)) !== false;) {
            if (strlen($line) >= $room) {
                return false;
            }
        }

        return true;
    };
    switch ($argv[1] ?? '') {
        case 'options': exit($options());
        case 'name': exit($connection['database']);
        case 'server': exit(str_contains((string) DB::scalar('select version()'), 'MariaDB') ? 'MariaDB' : 'MySQL');
        case 'fits': exit($fits($argv[2]) ? 0 : 1);
    }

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
