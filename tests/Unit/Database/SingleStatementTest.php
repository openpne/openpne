<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Database\SingleStatement;
use Illuminate\Database\Connection;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class SingleStatementTest extends TestCase
{
    private const DEADLOCK = 'Deadlock found when trying to get lock; try restarting transaction';

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
    }

    private function runsUntilDone(string $message, int $failures, int $level = 0): int
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('transactionLevel')->willReturn($level);
        $runs = 0;

        try {
            SingleStatement::redo($connection, function () use (&$runs, $message, $failures): void {
                if (++$runs <= $failures) {
                    throw new RuntimeException($message);
                }
            });
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());

            return -$runs;
        }

        return $runs;
    }

    public function test_a_statement_refused_over_a_lock_is_run_again(): void
    {
        $this->assertSame(3, $this->runsUntilDone(self::DEADLOCK, 2));
        $this->assertSame(2, $this->runsUntilDone('database is locked', 1));
        $this->assertSame(2, $this->runsUntilDone('Lock wait timeout exceeded; try restarting transaction', 1));
    }

    public function test_it_is_given_up_after_five_runs(): void
    {
        $this->assertSame(-5, $this->runsUntilDone(self::DEADLOCK, 9));
    }

    public function test_another_error_is_not_repeated(): void
    {
        $this->assertSame(-1, $this->runsUntilDone('Column not found', 1));
    }

    public function test_inside_a_transaction_nothing_is_repeated(): void
    {
        $this->assertSame(-1, $this->runsUntilDone(self::DEADLOCK, 1, level: 1));
    }
}
