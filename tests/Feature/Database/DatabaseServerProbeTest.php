<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Database\DatabaseServer;
use App\Database\DatabaseServerProbe;
use Illuminate\Support\Facades\DB;
use Pdo\Mysql;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DatabaseServerProbeTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::purge('probe_test');

        parent::tearDown();
    }

    public function test_a_sqlite_connection_has_no_server_and_is_not_opened(): void
    {
        config(['database.connections.probe_test' => ['driver' => 'sqlite', 'database' => '/nowhere/database.sqlite', 'prefix' => '']]);

        $this->assertNull((new DatabaseServerProbe)->behind('probe_test'));
    }

    public function test_the_test_server_is_one_openpne_runs_on(): void
    {
        $server = $this->serverUnderTest();

        $this->assertProbed($server, (new DatabaseServerProbe)->behind((string) config('database.default')));
    }

    public function test_a_server_refusing_only_the_connections_collation_is_asked_again_without_one(): void
    {
        $server = $this->serverUnderTest();
        // No server has it, where a later MariaDB may take MySQL's utf8mb4_0900_bin.
        config(['database.connections.probe_test' => [...config('database.connections.'.config('database.default')), 'collation' => 'utf8mb4_no_such_bin']]);

        $this->assertProbed($server, (new DatabaseServerProbe)->behind('probe_test'));
        $this->assertArrayNotHasKey('openpne_server_probe', DB::getConnections());
    }

    public function test_the_other_databases_connection_pointed_at_the_test_server_is_still_told_apart(): void
    {
        $server = $this->serverUnderTest();
        $other = config('database.connections.'.($server === 'mysql' ? 'mariadb' : 'mysql'));
        $this->assertArrayHasKey(Mysql::ATTR_INIT_COMMAND, config('database.connections.mariadb.options'));
        config(['database.connections.probe_test' => [
            ...config('database.connections.'.config('database.default')),
            'driver' => $other['driver'], 'collation' => $other['collation'], 'options' => $other['options'],
        ]]);

        $this->assertProbed($server, (new DatabaseServerProbe)->behind('probe_test'));
    }

    #[DataProvider('mysqlFamilyDrivers')]
    public function test_a_server_that_cannot_be_reached_throws_what_connecting_threw(string $driver): void
    {
        config(['database.connections.probe_test' => [
            'driver' => $driver, 'host' => '127.0.0.1', 'port' => 1, 'database' => 'site_db',
            'username' => 'site', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_0900_bin', 'prefix' => '',
        ]]);

        $this->expectException(PDOException::class);
        (new DatabaseServerProbe)->behind('probe_test');
    }

    /** @return array<string, array{string}> */
    public static function mysqlFamilyDrivers(): array
    {
        return ['mysql' => ['mysql'], 'mariadb' => ['mariadb']];
    }

    /** @return 'mysql'|'mariadb' */
    private function serverUnderTest(): string
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs the MySQL or MariaDB test connection.');
        }

        return $driver;
    }

    private function assertProbed(string $expected, ?DatabaseServer $server): void
    {
        $this->assertNotNull($server);
        $this->assertSame([$expected === 'mariadb', true], [$server->mariaDb, $server->supported()]);
    }
}
