<?php

namespace App\Files;

use App\Database\StoredTime;
use App\Models\File;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/**
 * The connection is resolved per call from the File's own connection and never cached, so the bytes
 * land in the database its metadata is in even if that connection is reconfigured. A read takes the
 * BLOB in parts; a write buffers it whole (docs/internals/file-storage.md, "Memory shape").
 */
class DbBlobFileStorage implements FileStorage
{
    /** A picture as the browser sends it is mostly one part, and the server reads the whole BLOB for each. */
    private const PART_BYTES = 1024 * 1024;

    /** So a large file takes larger parts instead of a number of reads that grows with it. */
    private const MOST_PARTS = 8;

    public function writeStream(File $file, $stream): void
    {
        $contents = stream_get_contents($stream);

        if ($contents === false) {
            throw new RuntimeException("Unable to read the input stream for file [{$file->id}].");
        }

        $connection = DB::connection($file->getConnectionName());
        $now = StoredTime::format(now());

        // Take the connection's own PDO so the write joins any transaction open on it.
        $pdo = $connection->getPdo();

        // Bind the bytes as a LOB: on both SQLite and MySQL, PARAM_STR can corrupt embedded NUL and
        // high bytes through text binding or emulated-prepare quoting.
        if ($this->exists($file)) {
            $statement = $pdo->prepare('update file_bin set bin = ?, updated_at = ? where file_id = ?');
            $statement->bindValue(1, $contents, PDO::PARAM_LOB);
            $statement->bindValue(2, $now, PDO::PARAM_STR);
            $statement->bindValue(3, $file->id, PDO::PARAM_INT);
        } else {
            $statement = $pdo->prepare('insert into file_bin (file_id, bin, created_at, updated_at) values (?, ?, ?, ?)');
            $statement->bindValue(1, $file->id, PDO::PARAM_INT);
            $statement->bindValue(2, $contents, PDO::PARAM_LOB);
            $statement->bindValue(3, $now, PDO::PARAM_STR);
            $statement->bindValue(4, $now, PDO::PARAM_STR);
        }

        $statement->execute();
    }

    public function readStream(File $file)
    {
        $stored = DB::connection($file->getConnectionName())->table('file_bin')->where('file_id', $file->id);
        $part = fn (int $from, int $length): ?object => (clone $stored)
            ->selectRaw('length(bin) as total, substr(bin, ?, ?) as part', [$from + 1, $length])
            ->first();

        $row = $part(0, self::PART_BYTES);

        if ($row === null) {
            throw new StoredBytesMissingException("No stored bytes for file [{$file->id}].");
        }

        $total = (int) $row->total;
        $length = max(self::PART_BYTES, (int) ceil($total / self::MOST_PARTS));
        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw new RuntimeException("Unable to open a temporary stream for file [{$file->id}].");
        }

        for ($read = 0; ;) {
            $bytes = (string) $row?->part;
            $read += strlen($bytes);

            // A row deleted between two parts must not pass for a shorter file, nor a full temporary disk.
            if (fwrite($stream, $bytes) !== strlen($bytes) || (int) $row?->total !== $total || ($read < $total && $bytes === '')) {
                throw new RuntimeException("Unable to read all the stored bytes of file [{$file->id}].");
            }

            if ($read >= $total) {
                break;
            }

            // Let go before the next part arrives, or two are held at once.
            unset($bytes, $row);
            $row = $part($read, $length);
        }

        rewind($stream);

        return $stream;
    }

    public function delete(File $file): void
    {
        DB::connection($file->getConnectionName())
            ->table('file_bin')
            ->where('file_id', $file->id)
            ->delete();
    }

    public function exists(File $file): bool
    {
        return DB::connection($file->getConnectionName())
            ->table('file_bin')
            ->where('file_id', $file->id)
            ->exists();
    }
}
