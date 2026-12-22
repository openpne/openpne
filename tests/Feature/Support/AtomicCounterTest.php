<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Support\AtomicCounter;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AtomicCounterTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['array' => ['array'], 'database' => ['database']];
    }

    #[DataProvider('stores')]
    public function test_attempts_up_to_the_limit_pass_and_the_next_is_told_when_to_retry(string $store): void
    {
        config(['cache.default' => $store]);
        $this->freezeSecond();

        $this->assertSame(0, AtomicCounter::spend('probe', 2, 60));
        $this->travel(20)->seconds();
        $this->assertSame(0, AtomicCounter::spend('probe', 2, 60));
        $this->assertSame(40, AtomicCounter::spend('probe', 2, 60));
        $this->assertSame(0, AtomicCounter::spend('other', 2, 60));

        $this->travel(41)->seconds();
        $this->assertSame(0, AtomicCounter::spend('probe', 2, 60));
    }

    /** The listener stands in for requests that are counted after this one has read the count. */
    public function test_an_attempt_counted_past_the_limit_is_refused_though_it_read_a_free_window(): void
    {
        $filled = false;
        Event::listen(CacheMissed::class, function (CacheMissed $event) use (&$filled): void {
            if ($event->key === 'probe' && ! $filled) {
                $filled = true;
                Cache::put('probe', 2, 60);
            }
        });

        $this->assertGreaterThan(0, AtomicCounter::spend('probe', 2, 60));
        $this->assertTrue($filled);
    }
}
