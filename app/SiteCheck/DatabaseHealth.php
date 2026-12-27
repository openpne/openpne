<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Database\InstantColumns;
use App\Files\AttachmentLimit;
use App\Files\UploadLimit;
use App\Models\Member;
use App\Support\ReadOnlySite;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use PDOException;
use Throwable;

/** Whether the database of an installed site is whole and takes writes, which answering does not say. */
final class DatabaseHealth
{
    /** Without a column that names a moment, so not in InstantColumns. */
    private const OTHER_TABLES = ['cache', 'cache_locks', 'file_bin', 'jobs', 'sessions', 'sns_settings'];

    /** Listed in InstantColumns for the sites that still have them. */
    private const GONE_TABLES = [];

    private const LOCK_WAIT_SECONDS = 5;

    /** About ten seconds of reading. */
    private const READ_THROUGH_BYTES = 1024 ** 3;

    /** Without WAL the site's writes wait until it is read. */
    private const READ_THROUGH_BYTES_LOCKED = 100 * 1024 ** 2;

    private const SECRETS_TRIED = 50;

    /** Before the first connection: SQLite may wait a minute for each statement, and MySQL a year for a table. */
    public static function waitBriefly(string $name): void
    {
        if (config("database.connections.{$name}.driver") === 'sqlite' && ! array_key_exists($name, DB::getConnections())) {
            config(["database.connections.{$name}.busy_timeout" => self::LOCK_WAIT_SECONDS * 1000]);
        }
    }

    public static function waitBrieflyOn(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'sqlite') {
            $connection->statement('SET SESSION lock_wait_timeout = '.self::LOCK_WAIT_SECONDS.', SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);
        }
    }

    /** What another program's lock is called, or null where $e says something else. */
    public static function locked(Throwable $e): ?Finding
    {
        $name = (string) config('database.default');
        $replace = ['seconds' => self::LOCK_WAIT_SECONDS];

        // The number of a SQLite error is that of no lock in MySQL.
        return match (true) {
            config("database.connections.{$name}.driver") === 'sqlite' => in_array(self::number($e), [5, 6], true)
                ? Finding::fail('db.writes', 'db_locked', [...$replace, 'path' => (string) config("database.connections.{$name}.database")])
                : null,
            default => self::number($e) === 1205 ? Finding::fail('db.writes', 'db_locked_server', $replace) : null,
        };
    }

    /** The connection's own refusal, with what to do about it where its number says. */
    public static function refusal(Throwable $e): Finding
    {
        if (($locked = self::locked($e)) !== null) {
            return $locked;
        }
        $message = match (self::number($e)) {
            1044, 1045 => 'db_connect_password',
            2002, 2003 => 'db_connect_unreached',
            1040, 1203, 1226 => 'db_connect_limit',
            default => 'db_connect_failed',
        };

        return Finding::fail('db.connect', $message, ['reason' => InstalledCheck::reason($e)]);
    }

    /** Null where the site was closed to writes on purpose. */
    public function writes(): ?Finding
    {
        if (ReadOnlySite::declared()) {
            return null;
        }
        $connection = DB::connection();
        $sqlite = $connection->getDriverName() === 'sqlite';
        $path = $sqlite ? (string) $connection->getConfig('database') : '';

        try {
            self::tryAWrite($connection);

            return Finding::ok('db.writes', 'db_writes');
        } catch (QueryException|PDOException $e) {
            return self::locked($e) ?? match (true) {
                $sqlite => Finding::fail('db.writes', 'db_writes_refused_sqlite', ['reason' => self::said($e), 'path' => $path]),
                default => Finding::fail('db.writes', 'db_writes_refused', ['reason' => self::said($e)]),
            };
        }
    }

    /** A row put in and taken back, so that nothing of it stays. */
    private static function tryAWrite(Connection $connection): void
    {
        $connection->beginTransaction();
        try {
            $connection->table('cache')->insert(['key' => 'openpne-check-'.bin2hex(random_bytes(16)), 'value' => '', 'expiration' => 0]);
        } finally {
            rescue(fn () => $connection->rollBack(), report: false);
        }
    }

    /** MySQL and MariaDB alone: a file is written as one row, so one larger than a packet cannot be posted. */
    public function packet(): ?Finding
    {
        $connection = DB::connection();

        return $connection->getDriverName() === 'sqlite' ? null : self::packetOf((int) $connection->scalar('select @@max_allowed_packet'));
    }

    public static function packetOf(int $bytes): ?Finding
    {
        $largest = max(UploadLimit::bytes(), AttachmentLimit::bytes());

        // What goes along with the file in its row is far below a megabyte.
        return $bytes > $largest + 1024 ? null : Finding::warn('db.packet', 'db_packet_small', [
            'value' => $bytes % 1048576 === 0 ? intdiv($bytes, 1048576).'M' : intdiv($bytes, 1024).'K',
            'needed' => intdiv($largest, 1048576) + 1 .'M',
        ]);
    }

    /** For a database whose migrations have all run. */
    public function tables(): ?Finding
    {
        $missing = array_values(array_filter(
            array_diff([...array_keys(InstantColumns::TABLES), ...self::OTHER_TABLES], self::GONE_TABLES),
            static fn (string $table): bool => ! Schema::hasTable($table),
        ));

        return $missing === [] ? null : Finding::fail('db.tables', 'db_tables_missing', ['list' => implode(', ', $missing)]);
    }

    /** SQLite alone: MySQL and MariaDB keep checksums and log what does not fit them. */
    public function whole(): ?Finding
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            return null;
        }
        $path = (string) $connection->getConfig('database');
        $wal = strtolower((string) $connection->scalar('PRAGMA journal_mode')) === 'wal';
        if ((int) @filesize($path) > ($wal ? self::READ_THROUGH_BYTES : self::READ_THROUGH_BYTES_LOCKED)) {
            return Finding::unknown('db.whole', 'db_whole_large', ['path' => $path]);
        }

        try {
            $said = (string) (((array) $connection->selectOne('PRAGMA integrity_check(1)'))['integrity_check'] ?? '');
        } catch (QueryException $e) {
            if (($locked = self::locked($e)) !== null) {
                return $locked;
            }
            $said = self::said($e);
        }

        return match (true) {
            $said === 'ok' => Finding::ok('db.whole', 'db_whole'),
            preg_match('/^(?:row \d+ missing from|wrong # of entries in|non-unique entry in) index /', $said) === 1 => Finding::fail('db.whole', 'db_index_damaged', ['reason' => $said, 'path' => $path]),
            default => Finding::fail('db.whole', 'db_damaged', ['reason' => Str::limit(trim((string) preg_replace('/\s+/', ' ', $said)), 200)]),
        };
    }

    /** The members' second factors are what the site keeps encrypted. */
    public function key(): ?Finding
    {
        if (blank(config('app.key'))) {
            return null;
        }
        $secrets = Member::query()->whereNotNull('two_factor_secret')->orderBy('id')->limit(self::SECRETS_TRIED)->toBase()->pluck('two_factor_secret');
        try {
            foreach ($secrets as $secret) {
                Fortify::currentEncrypter()->decrypt((string) $secret);
            }
        } catch (DecryptException) {
            return Finding::fail('app.key_fits', 'app_key_other');
        }

        return null;
    }

    private static function number(Throwable $e): int
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof PDOException && isset($e->errorInfo[1])) {
                return (int) $e->errorInfo[1];
            }
        }

        return 0;
    }

    /** Without the query the framework adds. */
    private static function said(Throwable $e): string
    {
        return InstalledCheck::reason($e instanceof QueryException && $e->getPrevious() !== null ? $e->getPrevious() : $e);
    }
}
