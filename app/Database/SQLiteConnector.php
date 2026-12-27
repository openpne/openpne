<?php

declare(strict_types=1);

namespace App\Database;

use App\Support\ReadOnlySite;
use Illuminate\Database\Connectors\SQLiteConnector as FrameworkSQLiteConnector;
use PDOException;

/**
 * A database in WAL cannot be opened, not even to be read, where SQLite cannot make the `-shm` file beside it: on a full
 * disk, or in a directory made read-only. With no `-wal` or `-journal` file left, or an empty one, everything committed is in the
 * database itself, and nobody else can open it to write either, so it is read as a file that does not change. A site whose
 * disk has room again is opened as always from the next request on.
 */
class SQLiteConnector extends FrameworkSQLiteConnector
{
    /** 8 and 14: the `-shm` cannot be made. 10: I/O error, which a full disk gives. */
    private const NO_ROOM = [8, 10, 14];

    public function connect(array $config)
    {
        try {
            $connection = parent::connect($config);
            // Opens the file, which the constructor leaves to the first statement.
            $connection->query('pragma schema_version')->closeCursor();
            if (ReadOnlySite::guardsConnections()) {
                $connection->exec('pragma query_only = 1');
            }

            return $connection;
        } catch (PDOException $e) {
            $path = realpath((string) $config['database']);
            if (! in_array((int) ($e->errorInfo[1] ?? 0), self::NO_ROOM, true) || $path === false || app()->runningInConsole() || self::unfinished($path)) {
                throw $e;
            }

            return $this->createConnection('sqlite:file:'.str_replace('%2F', '/', rawurlencode($path)).'?immutable=1', $config, $this->getOptions($config));
        }
    }

    /** Whether a file beside the database holds what belongs in it: commits (`-wal`), or the way back out of a write that was cut off (`-journal`). */
    private static function unfinished(string $path): bool
    {
        return (int) @filesize($path.'-wal') > 0 || (int) @filesize($path.'-journal') > 0;
    }
}
