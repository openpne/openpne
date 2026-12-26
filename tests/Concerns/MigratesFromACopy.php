<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Support\MigratedDatabase;

/**
 * DatabaseMigrations, but the migrations run once in a process: on SQLite each test gets a file of its own copied
 * from the one they made, and on the other engines what a test changed is put back (MigratedSchema).
 */
trait MigratesFromACopy
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateForThisTest;
    }

    public function runDatabaseMigrations(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            $this->beforeRefreshingDatabase();
            // Another test may have left rows, or a schema of its own.
            RefreshDatabaseState::$migrated = false;
            $this->migrateServerOnce();
            $this->beforeApplicationDestroyed(static fn () => RefreshDatabaseState::$migrated = false);

            return;
        }
        if ($connection->getDatabaseName() !== ':memory:') {
            $this->migrateForThisTest();

            return;
        }

        if (MigratedDatabase::$file === null) {
            $file = $this->newDatabase();
            $this->connectTo($connection->getName(), $file);
            $this->refreshTestDatabase();
            MigratedDatabase::$file = $file;
        }

        $file = $this->newDatabase();
        // Closed first, so that all of it is in the file.
        DB::purge($connection->getName());
        copy(MigratedDatabase::$file, $file);
        $this->connectTo($connection->getName(), $file);
    }

    private function connectTo(string $connection, string $file): void
    {
        // Nothing here has to outlive the process, so nothing is waited for to reach the disk.
        config(["database.connections.{$connection}.database" => $file, "database.connections.{$connection}.synchronous" => 'OFF']);
        DB::purge($connection);
    }

    private function newDatabase(): string
    {
        $file = sys_get_temp_dir().'/openpne-migrated-'.getmypid().'-'.bin2hex(random_bytes(4)).'.sqlite';
        touch($file);
        // At the end of the process and not of the test, whose own clearing up may still ask the database.
        register_shutdown_function(static fn () => @unlink($file));

        return $file;
    }
}
