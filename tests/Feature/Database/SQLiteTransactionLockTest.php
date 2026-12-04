<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Each case opens its own SQLite file and a second connection to it, so it holds on every CI lane. */
class SQLiteTransactionLockTest extends TestCase
{
    private string $dir;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/openpne-txlock-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->dir);
        $this->file = $this->dir.'/site.sqlite';
        touch($this->file);
    }

    protected function tearDown(): void
    {
        DB::purge('txlock');
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function journals(): array
    {
        return ['WAL' => ['wal'], 'a rollback journal' => ['delete']];
    }

    #[DataProvider('journals')]
    public function test_a_transaction_holds_the_write_lock_from_its_start(string $journal): void
    {
        $db = $this->connect($journal);
        $db->statement('create table probe (id integer primary key autoincrement, v integer not null)');
        $db->table('probe')->insert(['v' => 0]);

        $seen = [];
        $db->transaction(function () use ($db, &$seen): void {
            $seen[] = $this->otherWriter();
            $v = $db->table('probe')->value('v');
            $seen[] = $this->otherWriter();
            $db->table('probe')->update(['v' => $v + 1]);
        });

        $this->assertSame(['busy', 'busy'], $seen);
        $this->assertSame(1, (int) $db->table('probe')->value('v'));
    }

    public function test_a_write_committed_elsewhere_cannot_land_between_a_read_and_the_write(): void
    {
        $db = $this->connect('wal');
        $db->statement('create table probe (id integer primary key autoincrement, v integer not null)');
        $db->table('probe')->insert(['v' => 0]);

        $raced = null;
        $db->transaction(function () use ($db, &$raced): void {
            $v = $db->table('probe')->value('v');
            $raced = $this->otherWrite('update probe set v = 99');
            $db->table('probe')->update(['v' => $v + 1]);
        });

        $this->assertSame('busy', $raced);
        $this->assertSame(1, (int) $db->table('probe')->value('v'));
    }

    public function test_a_database_without_sqlite_sequence_still_runs_transactions(): void
    {
        $db = $this->connect('wal');

        $db->transaction(function () use ($db): void {
            $db->statement('create table plain (id integer primary key)');
            $db->transaction(fn () => $db->table('plain')->insert(['id' => 1]));
        });

        $this->assertSame(1, $db->table('plain')->count());
        $this->assertSame(0, $db->transactionLevel());
    }

    public function test_a_commit_that_times_out_releases_the_lock(): void
    {
        $db = $this->connect('delete', busyTimeout: 200);
        $db->statement('create table probe (id integer primary key autoincrement, v integer)');
        $db->table('probe')->insert(['v' => 1]);
        $reader = $this->pdo();
        $reader->beginTransaction();
        $reader->query('select count(*) from probe')->fetchColumn();

        try {
            $db->transaction(fn () => $db->table('probe')->count());
            $this->fail('the commit did not wait for the open reader');
        } catch (PDOException $e) {
            $this->assertStringContainsString('database is locked', $e->getMessage());
        }
        $reader->commit();
        $reader = null;

        $this->assertSame('1', (string) $this->pdo()->query('select v from probe')->fetchColumn());
        $this->assertSame('committed', $this->otherWrite('update probe set v = 2'));
        $this->assertSame(0, $db->transactionLevel());
        $db->transaction(fn () => $db->table('probe')->update(['v' => 3]));
        $this->assertSame(3, (int) $db->table('probe')->value('v'));
    }

    public function test_a_temporary_autoincrement_table_does_not_move_the_lock_off_the_database(): void
    {
        $db = $this->connect('wal');
        $db->statement('create table probe (id integer primary key autoincrement, v integer)');
        $db->statement('create temp table scratch (id integer primary key autoincrement)');

        $seen = null;
        $db->transaction(function () use (&$seen): void {
            $seen = $this->otherWriter();
        });

        $this->assertSame('busy', $seen);
    }

    public function test_a_lock_not_taken_in_time_leaves_no_transaction_open(): void
    {
        $db = $this->connect('wal', busyTimeout: 50);
        $db->statement('create table probe (id integer primary key autoincrement, v integer not null)');
        $db->table('probe')->insert(['v' => 0]);
        $holder = $this->pdo();
        $holder->exec('begin immediate');

        $ran = false;
        try {
            $db->transaction(function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('the transaction began while another connection held the lock');
        } catch (PDOException $e) {
            $this->assertStringContainsString('database is locked', $e->getMessage());
        }
        $holder->exec('rollback');

        $this->assertFalse($ran);
        $this->assertSame(0, $db->transactionLevel());
        $db->transaction(fn () => $db->table('probe')->update(['v' => 2]));
        $this->assertSame(2, (int) $db->table('probe')->value('v'));
    }

    public function test_another_transaction_mode_keeps_its_meaning(): void
    {
        $db = $this->connect('wal', mode: 'DEFERRED');
        $db->statement('create table probe (id integer primary key autoincrement, v integer)');

        $seen = null;
        $db->transaction(function () use (&$seen): void {
            $seen = $this->otherWriter();
        });

        $this->assertSame('began', $seen);
    }

    private function connect(?string $journal, ?int $busyTimeout = null, ?string $mode = null): Connection
    {
        config(['database.connections.txlock' => [
            'driver' => 'sqlite',
            'database' => $this->file,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => $busyTimeout,
            'journal_mode' => $journal,
            'synchronous' => null,
            'transaction_mode' => $mode ?? config('database.connections.sqlite.transaction_mode'),
        ]]);
        DB::purge('txlock');

        return DB::connection('txlock');
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite:'.$this->file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('pragma busy_timeout = 0');

        return $pdo;
    }

    private function otherWriter(): string
    {
        $pdo = $this->pdo();
        try {
            $pdo->exec('begin immediate');
            $pdo->exec('rollback');

            return 'began';
        } catch (PDOException $e) {
            return str_contains($e->getMessage(), 'database is locked') ? 'busy' : throw new RuntimeException($e->getMessage());
        }
    }

    private function otherWrite(string $sql): string
    {
        try {
            $this->pdo()->exec($sql);

            return 'committed';
        } catch (PDOException $e) {
            return str_contains($e->getMessage(), 'database is locked') ? 'busy' : throw new RuntimeException($e->getMessage());
        }
    }
}
