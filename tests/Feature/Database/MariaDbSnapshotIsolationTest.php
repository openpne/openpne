<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Pdo\Mysql;
use Tests\TestCase;

class MariaDbSnapshotIsolationTest extends TestCase
{
    private const ACCESS_DENIED = 1227;

    public function test_every_session_of_the_mariadb_connection_has_it_off_whatever_the_global_value(): void
    {
        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Needs the MariaDB test connection.');
        }
        $global = DB::selectOne("SHOW GLOBAL VARIABLES LIKE 'innodb_snapshot_isolation'")?->Value;
        if ($global === null) {
            $this->markTestSkipped('This MariaDB has no innodb_snapshot_isolation.');
        }
        try {
            DB::statement('SET GLOBAL innodb_snapshot_isolation = ON');
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== self::ACCESS_DENIED) {
                throw $e;
            }
            $this->markTestSkipped('The test user cannot set a global variable.');
        }

        $config = config('database.connections.'.config('database.default'));
        try {
            config(['database.connections.snapshot_test' => $config, 'database.connections.snapshot_test_bare' => [
                ...$config, 'options' => array_diff_key($config['options'], [Mysql::ATTR_INIT_COMMAND => true]),
            ]]);
            $setter = DB::scalar('select connection_id()');

            $first = $this->snapshotIsolationOf('snapshot_test');
            DB::reconnect('snapshot_test');
            $again = $this->snapshotIsolationOf('snapshot_test');
            $bare = $this->snapshotIsolationOf('snapshot_test_bare');
        } finally {
            DB::statement("SET GLOBAL innodb_snapshot_isolation = {$global}");
            DB::purge('snapshot_test');
            DB::purge('snapshot_test_bare');
        }

        $this->assertNotContains($setter, [$first[0], $again[0], $bare[0]]);
        $this->assertNotSame($first[0], $again[0]);
        $this->assertSame(['OFF', 'OFF', 'ON'], [$first[1], $again[1], $bare[1]]);
    }

    /** @return array{mixed, string} */
    private function snapshotIsolationOf(string $connection): array
    {
        $row = DB::connection($connection)->selectOne('select connection_id() as id, @@session.innodb_snapshot_isolation as value');

        return [$row->id, ((int) $row->value) === 1 ? 'ON' : 'OFF'];
    }
}
