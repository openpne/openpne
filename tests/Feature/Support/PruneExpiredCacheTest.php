<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Member;
use App\Support\PruneExpiredCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PruneExpiredCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'database']);
    }

    public function test_the_first_signed_in_request_of_a_day_drops_what_expired_more_than_a_day_ago(): void
    {
        Cache::forever('kept', 1);
        Cache::put('long', 1, now()->addWeek());
        foreach (range(1, 600) as $address) {
            Cache::put("login|{$address}", 1, 60);
        }
        $this->travel(2)->days();
        Cache::put('just expired', 1, 60);
        $this->travel(2)->minutes();
        $this->assertSame(603, DB::table('cache')->count());

        $this->actingAs(Member::factory()->create())->get('/dashboard');

        $this->assertSame(1, Cache::get('kept'));
        $this->assertSame(1, Cache::get('long'));
        $keys = DB::table('cache')->pluck('key');
        $this->assertTrue($keys->contains(fn (string $key): bool => str_ends_with($key, 'just expired')));
        $this->assertFalse($keys->contains(fn (string $key): bool => str_contains($key, 'login|')));
    }

    public function test_it_stops_at_its_time_limit_and_goes_on_the_next_time(): void
    {
        foreach (range(1, 600) as $n) {
            Cache::put("old {$n}", 1, 60);
        }
        $this->travel(2)->days();

        $this->assertSame(500, PruneExpiredCache::run(0.0));
        $this->assertSame(100, PruneExpiredCache::run(0.0));
        $this->assertSame(0, PruneExpiredCache::run(5.0));
    }

    public function test_another_store_is_left_to_itself(): void
    {
        config(['cache.default' => 'array']);

        $this->assertSame(0, PruneExpiredCache::run(5.0));
    }
}
