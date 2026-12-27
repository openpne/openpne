<?php

declare(strict_types=1);

namespace App\Database;

use App\Support\ReadOnlySite;
use Illuminate\Database\Connectors\ConnectorInterface;
use Illuminate\Support\Sleep;
use PDO;
use PDOException;

/**
 * Waits a moment when the server has no connection left (docs/internals/runtime.md, "Database server"). A host
 * often allows an account fewer than it runs PHP processes, and a page is done with its own in a fraction of a second.
 */
final readonly class PatientConnector implements ConnectorInterface
{
    /** 1040: the server's own limit. 1203 and 1226: the account's. */
    private const FULL = [1040, 1203, 1226];

    private const WAIT_MILLISECONDS = 3000;

    public function __construct(private ConnectorInterface $connector) {}

    public function connect(array $config): PDO
    {
        for ($waited = 0; ; $waited += $pause) {
            try {
                $connection = $this->connector->connect($config);
                if (ReadOnlySite::guardsConnections()) {
                    $connection->exec('set session transaction read only');
                }

                return $connection;
            } catch (PDOException $e) {
                if ($waited >= self::WAIT_MILLISECONDS || ! self::full($e)) {
                    throw $e;
                }

                $pause = random_int(20, 60);
                Sleep::for($pause)->milliseconds();
            }
        }
    }

    private static function full(PDOException $e): bool
    {
        $code = (int) ($e->errorInfo[1] ?? $e->getCode());

        // 1226 is also an hour's quota of queries or connections, which no short wait brings back.
        return in_array($code, self::FULL, true)
            && ($code !== 1226 || str_contains($e->getMessage(), 'max_user_connections'));
    }
}
