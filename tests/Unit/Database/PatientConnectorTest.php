<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Database\PatientConnector;
use Illuminate\Database\Connectors\ConnectorInterface;
use Illuminate\Support\Sleep;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PatientConnectorTest extends TestCase
{
    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    public function test_the_site_connects_with_it(): void
    {
        $this->assertInstanceOf(PatientConnector::class, $this->app->make('db.connector.mysql'));
        $this->assertInstanceOf(PatientConnector::class, $this->app->make('db.connector.mariadb'));
    }

    #[DataProvider('full')]
    public function test_it_waits_for_a_connection_another_request_gives_back(int $code, string $message): void
    {
        $this->assertInstanceOf(PDO::class, $this->connector($code, $message, 3)->connect([]));
        $this->assertSame(4, $this->calls);
    }

    /** @return array<string, array{int, string}> */
    public static function full(): array
    {
        return [
            'the server' => [1040, 'Too many connections'],
            'the account' => [1203, 'User u already has more than \'max_user_connections\' active connections'],
            'the account\'s own limit' => [1226, 'User \'u\' has exceeded the \'max_user_connections\' resource (current value: 3)'],
        ];
    }

    public function test_it_gives_up_after_some_seconds(): void
    {
        $this->expectExceptionMessage('Too many connections');
        try {
            $this->connector(1040, 'Too many connections', PHP_INT_MAX)->connect([]);
        } finally {
            $this->assertGreaterThan(50, $this->calls);
            $this->assertLessThan(160, $this->calls);
        }
    }

    #[DataProvider('final')]
    public function test_any_other_refusal_is_thrown_at_once(int $code, string $message): void
    {
        $this->expectExceptionMessage($message);
        try {
            $this->connector($code, $message, 1)->connect([]);
        } finally {
            $this->assertSame(1, $this->calls);
        }
    }

    /** @return array<string, array{int, string}> */
    public static function final(): array
    {
        return [
            'a wrong password' => [1045, 'Access denied'],
            'an hour\'s quota' => [1226, 'User \'u\' has exceeded the \'max_connections_per_hour\' resource (current value: 9)'],
        ];
    }

    private function connector(int $code, string $message, int $refusals): PatientConnector
    {
        return new PatientConnector(new class($code, $message, $refusals, $this->calls) implements ConnectorInterface
        {
            public function __construct(private int $code, private string $message, private int $refusals, private int &$calls) {}

            public function connect(array $config): PDO
            {
                if ($this->calls++ < $this->refusals) {
                    $e = new PDOException("SQLSTATE[HY000] [{$this->code}] {$this->message}", $this->code);
                    $e->errorInfo = ['HY000', $this->code, $this->message];
                    throw $e;
                }

                return new PDO('sqlite::memory:');
            }
        });
    }
}
