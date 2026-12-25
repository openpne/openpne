<?php

namespace App\Database;

use Illuminate\Database\SQLiteConnection as BaseSQLiteConnection;
use PDO;
use PDOException;
use Throwable;

/** See docs/internals/runtime.md, "Row ids". */
class SQLiteConnection extends BaseSQLiteConnection
{
    use BindsTimesInUtc;

    public function getSchemaBuilder()
    {
        if (is_null($this->schemaGrammar)) {
            $this->useDefaultSchemaGrammar();
        }

        return new SQLiteSchemaBuilder($this);
    }

    /**
     * SQLite keeps a transaction whose COMMIT failed open with its lock, and Laravel rethrows without rolling it back, so the lock is released here.
     */
    protected function handleCommitTransactionException(Throwable $e, $currentAttempt, $maxAttempts)
    {
        try {
            parent::handleCommitTransactionException($e, $currentAttempt, $maxAttempts);
        } catch (Throwable $thrown) {
            if ($this->pdo instanceof PDO && $this->pdo->inTransaction()) {
                try {
                    $this->pdo->rollBack();
                } catch (PDOException) {
                    // A rollback that fails releases nothing more, and the commit's error is what to report.
                }
            }

            throw $thrown;
        }
    }
}
