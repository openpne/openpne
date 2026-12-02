<?php

namespace App\Database;

use Illuminate\Database\SQLiteConnection as BaseSQLiteConnection;
use PDO;
use PDOException;
use Throwable;

/** See docs/internals/runtime.md, "Row ids". */
class SQLiteConnection extends BaseSQLiteConnection
{
    private const SQLITE_READONLY = 8;

    public function getSchemaBuilder()
    {
        if (is_null($this->schemaGrammar)) {
            $this->useDefaultSchemaGrammar();
        }

        return new SQLiteSchemaBuilder($this);
    }

    /**
     * PHP 8.3's PDO commits only a transaction begun through its own API, and Laravel begins one in the configured mode only from PHP 8.4, so a write that matches no row takes the lock on every version.
     * A read-only database, or one without sqlite_sequence (which SQLite creates with the first AUTOINCREMENT table), keeps the deferred transaction.
     */
    protected function executeBeginTransactionStatement()
    {
        if (strtoupper((string) $this->getConfig('transaction_mode')) !== 'IMMEDIATE') {
            parent::executeBeginTransactionStatement();

            return;
        }

        $pdo = $this->getPdo();
        $pdo->beginTransaction();

        try {
            $pdo->exec('delete from main.sqlite_sequence where 0');
        } catch (PDOException $e) {
            if (($e->errorInfo[2] ?? null) === 'no such table: main.sqlite_sequence' || ($e->errorInfo[1] ?? null) === self::SQLITE_READONLY) {
                return;
            }

            try {
                $pdo->rollBack();
            } catch (PDOException) {
                // SQLite has already rolled back on this error, and the original one is what to report.
            }

            throw $e;
        }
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
