<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Database\TimesToUtc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Files of this version over a database whose times are still on the site's clock: a request would
 * write in UTC what `migrate` then moves once more.
 */
class WaitForTimesInUtcTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_request_waits_until_the_times_have_moved(): void
    {
        $this->beforeTheMove();

        $this->get('/login')->assertServiceUnavailable()->assertHeader('Retry-After', '60');
        $this->post('/login', ['email' => 'a@example.com', 'password' => 'x'])->assertServiceUnavailable();

        $this->afterTheMove();

        $this->get('/login')->assertOk();
    }

    public function test_rolling_the_move_back_holds_requests_again(): void
    {
        $this->get('/login')->assertOk();

        $this->beforeTheMove();

        $this->get('/login')->assertServiceUnavailable();
        $this->get('/up')->assertServiceUnavailable();
    }

    public function test_a_database_that_was_never_migrated_is_let_through(): void
    {
        DB::statement('ALTER TABLE migrations RENAME TO migrations_away');
        try {
            $this->assertTrue(TimesToUtc::movedForRequests());
        } finally {
            DB::statement('ALTER TABLE migrations_away RENAME TO migrations');
        }
    }

    private function beforeTheMove(): void
    {
        DB::table('migrations')->where('migration', TimesToUtc::MIGRATION)->delete();
    }

    private function afterTheMove(): void
    {
        DB::table('migrations')->insert(['migration' => TimesToUtc::MIGRATION, 'batch' => 99]);
    }
}
