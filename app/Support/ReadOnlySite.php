<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Log;
use PDOException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;
use WeakMap;

/**
 * The site while its database takes no write: declared by `openpne:read-only`, as for an update, or found out by a
 * write that failed (a full disk, a database made read-only). Pages go on being answered; what was only beside the page,
 * such as the time in the session's row or a cache entry, is left out.
 */
final class ReadOnlySite
{
    /** Tells the page why a 503 came (resources/js/lib/http-exception.ts). */
    public const HEADER = 'X-OpenPNE-Read-Only';

    /** Leads to what a notification is about, which marking it read is only beside. */
    private const OPENS = 'notifications/*/open';

    /** @var WeakMap<PDOException, true>|null */
    private static ?WeakMap $told = null;

    /** Whether the request is there to show something. */
    public static function reads(HttpRequest $request): bool
    {
        return $request->isMethodSafe() || $request->is(self::OPENS);
    }

    public static function file(): string
    {
        return storage_path('framework/read-only');
    }

    public static function declared(): bool
    {
        // Another process makes and removes it, which PHP does not see from a queue worker that has looked before.
        clearstatcache(true, self::file());

        return is_file(self::file());
    }

    /**
     * Whether a new connection has the database itself refuse what a request would write, so that none waits for a lock
     * or slips into a copy already taken. The commands still write: the update runs in one.
     */
    public static function guardsConnections(): bool
    {
        return ! app()->runningInConsole() && self::declared();
    }

    /**
     * Whether $e says that the database takes no write at all, and not that this one was wrong or had to wait.
     * SQLite: 8 read-only, 13 full. MySQL and MariaDB: 1290 --read-only, 1792 a read-only transaction,
     * 1836 InnoDB read-only, 1021 and 1114 full.
     */
    public static function caused(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof PDOException && in_array((int) ($e->errorInfo[1] ?? 0), [8, 13, 1290, 1792, 1836, 1021, 1114], true)) {
                return true;
            }
        }

        return false;
    }

    /** The 503 a write that the database could not take is answered with, or null for any other failure. */
    public static function refusal(PDOException $e): ?ServiceUnavailableHttpException
    {
        if (! self::caused($e)) {
            return null;
        }
        // Asked twice for each failure: for the report and for the answer.
        self::$told ??= new WeakMap;
        if (! self::declared() && ! isset(self::$told[$e])) {
            self::$told[$e] = true;
            // An HTTP exception is not reported, and whoever runs the site has to hear of this one. The log may be on the same full disk.
            rescue(fn () => Log::critical('The database takes no write: '.$e->getMessage(), ['exception' => $e]), report: false);
        }

        return new ServiceUnavailableHttpException(60, __('Nothing can be written just now.'), $e, headers: [self::HEADER => '1']);
    }

    /**
     * Does $write, and on a page view goes without it where the database takes no write. Only what the page can do without
     * goes in here. Anything but a page view fails as before, so that no limit on guesses is passed uncounted.
     *
     * @template T
     * @template U
     *
     * @param  Closure(): T  $write
     * @param  U  $without
     * @return T|U
     */
    public static function skip(Closure $write, mixed $without = null): mixed
    {
        try {
            return $write();
        } catch (Throwable $e) {
            if (app()->runningInConsole() || ! self::reads(request()) || ! self::caused($e)) {
                throw $e;
            }

            return $without;
        }
    }
}
