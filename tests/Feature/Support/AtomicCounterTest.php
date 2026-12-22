<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Support\AtomicCounter;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\FileStore;
use Illuminate\Filesystem\Filesystem;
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

    /** Redis, like `file` here, increments a missing entry into one that never expires. */
    public function test_an_entry_that_expired_just_before_the_increment_still_expires(): void
    {
        $path = storage_path('framework/testing/atomic-counter-'.getmypid());
        $files = new class(new Filesystem, $path) extends FileStore
        {
            public function add($key, $value, $seconds)
            {
                return false;
            }
        };
        Cache::extend('expiring', fn () => Cache::repository($files));
        config(['cache.default' => 'expiring', 'cache.stores.expiring' => ['driver' => 'expiring']]);

        try {
            $this->assertSame(1, AtomicCounter::hit('probe', 60));
            $this->assertSame(2, AtomicCounter::hit('probe', 60));
            $this->travel(61)->seconds();
            $this->assertNull(Cache::get('probe'));
        } finally {
            (new Filesystem)->deleteDirectory($path);
        }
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
