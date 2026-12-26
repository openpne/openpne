<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

/**
 * DatabaseMigrations, a second quicker on SQLite: the migrations run once in a process, and each test gets a
 * file of its own copied from what they made. The other engines migrate for every test as before.
 */
trait MigratesFromACopy
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateForThisTest;
    }

    private static ?string $migratedCopy = null;

    public function runDatabaseMigrations(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            $this->migrateForThisTest();

            return;
        }

        if (self::$migratedCopy === null) {
            $this->refreshTestDatabase();
            $copy = $this->newDatabasePath();
            DB::statement('VACUUM INTO ?', [$copy]);
            register_shutdown_function(static fn () => @unlink($copy));
            self::$migratedCopy = $copy;
        }

        $name = $connection->getName();
        $file = $this->newDatabasePath();
        // At the end of the process and not of the test, whose own clearing up may still ask the database.
        register_shutdown_function(static fn () => @unlink($file));
        copy(self::$migratedCopy, $file);
        // Nothing here has to outlive the test, so nothing is waited for to reach the disk.
        config(["database.connections.{$name}.database" => $file, "database.connections.{$name}.synchronous" => 'OFF']);
        DB::purge($name);

    }

    private function newDatabasePath(): string
    {
        return sys_get_temp_dir().'/openpne-migrated-'.getmypid().'-'.bin2hex(random_bytes(4)).'.sqlite';
    }
}
