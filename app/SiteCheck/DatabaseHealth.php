<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Database\InstantColumns;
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

    private const LOCK_WAIT_MS = 5000;

    /** Reading more takes minutes, which the site's writes wait for where the database is not in WAL. */
    public const READ_THROUGH_BYTES = 1024 ** 3;

    private const SECRETS_TRIED = 50;

    /** The connection's own refusal, with what to do about it where its number says. */
    public static function refusal(Throwable $e): Finding
    {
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
        $waits = $sqlite ? (int) $connection->selectOne('PRAGMA busy_timeout')->timeout : 0;

        try {
            if ($sqlite) {
                $connection->statement('PRAGMA busy_timeout = '.self::LOCK_WAIT_MS);
            }
            self::tryAWrite($connection);

            return Finding::ok('db.writes', 'db_writes');
        } catch (QueryException|PDOException $e) {
            return match (true) {
                $sqlite && in_array(self::number($e), [5, 6], true) => Finding::fail('db.writes', 'db_locked', ['seconds' => intdiv(self::LOCK_WAIT_MS, 1000), 'path' => $path]),
                $sqlite => Finding::fail('db.writes', 'db_writes_refused_sqlite', ['reason' => self::said($e), 'path' => $path]),
                default => Finding::fail('db.writes', 'db_writes_refused', ['reason' => self::said($e)]),
            };
        } finally {
            if ($sqlite) {
                rescue(fn () => $connection->statement('PRAGMA busy_timeout = '.$waits), report: false);
            }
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
        if ((int) @filesize($path) > self::READ_THROUGH_BYTES) {
            return Finding::unknown('db.whole', 'db_whole_large', ['path' => $path]);
        }

        try {
            $said = (string) (((array) $connection->selectOne('PRAGMA integrity_check(1)'))['integrity_check'] ?? '');
        } catch (QueryException $e) {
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
