<?php

declare(strict_types=1);

namespace Tests\Unit\Files;

use App\Files\ImageProcessorUnavailableException;
use App\Files\Imgproxy\SidecarPatience;
use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/** A request inside a request stands for another process: flock tells two handles apart in one process too. */
class SidecarPatienceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/openpne-sidecar-'.getmypid();
        File::deleteDirectory($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_any_number_asks_a_sidecar_that_answers(): void
    {
        $this->assertSame(5, $this->atOnce(5));
    }

    public function test_two_at_a_time_ask_one_that_went_silent(): void
    {
        $this->askAndGet(new RuntimeException('timed out'));

        $this->assertSame(2, $this->atOnce(2));

        $this->askAndGet(new RuntimeException('timed out'));
        $this->expectException(ImageProcessorUnavailableException::class);
        $this->atOnce(3);
    }

    public function test_one_answer_ends_it(): void
    {
        $this->askAndGet(new RuntimeException('timed out'));

        $this->ask(static fn (): bool => true);

        $this->assertSame(5, $this->atOnce(5));
    }

    public function test_a_silence_is_forgotten_after_ten_minutes(): void
    {
        $this->askAndGet(new RuntimeException('timed out'));
        touch($this->directory.'/sidecar-silent', time() - 601);

        $this->assertSame(5, $this->atOnce(5));
    }

    public function test_a_refused_connection_is_no_silence(): void
    {
        $this->askAndGet(new RuntimeException('refused'));

        $this->assertSame(5, $this->atOnce(5));
    }

    public function test_where_no_file_can_be_made_the_sidecar_is_asked(): void
    {
        $this->directory = '/dev/null/sidecar';
        $this->askAndGet(new RuntimeException('timed out'));

        $this->assertSame(5, $this->atOnce(5));
    }

    /** Asks from inside the request before it, and answers how many asked. */
    private function atOnce(int $processes): int
    {
        return $processes === 0 ? 0 : 1 + $this->ask(fn (): int => $this->atOnce($processes - 1));
    }

    private function askAndGet(RuntimeException $e): void
    {
        try {
            $this->ask(static fn () => throw $e);
        } catch (RuntimeException) {
        }
    }

    private function ask(Closure $ask): mixed
    {
        return (new SidecarPatience($this->directory))->run($ask, static fn (Throwable $e): bool => $e->getMessage() === 'timed out');
    }
}
