<?php

declare(strict_types=1);

namespace App\Database;

use Closure;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Runs one statement again when another process's locks made the database refuse it. Outside a transaction
 * a refused statement has changed nothing, and the framework reconnects by itself for a lost connection,
 * which it does not do inside one.
 */
final class SingleStatement
{
    private const TRIES = 5;

    /**
     * @template T
     *
     * @param  Closure(): T  $statement
     * @return T
     */
    public static function redo(Connection $connection, Closure $statement): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $statement();
            } catch (Throwable $e) {
                if ($try === self::TRIES || $connection->transactionLevel() > 0 || ! app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($e)) {
                    throw $e;
                }

                Sleep::for(random_int(10, 50) * $try)->milliseconds();
            }
        }
    }
}
