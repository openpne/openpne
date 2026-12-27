<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** docs/internals/runtime.md, "Site timezone". */
class TimesPast2038Test extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function days(): array
    {
        return ['before the limit of 32 bits' => ['2038-01-19 03:14:00 UTC'], 'after it' => ['2038-01-19 03:15:00 UTC'], 'years later' => ['2046-12-31 12:00:00 UTC']];
    }

    #[DataProvider('days')]
    public function test_a_session_kept_in_the_database_is_stored(string $day): void
    {
        config(['session.driver' => 'database']);
        $this->travelTo($day);
        $member = Member::factory()->create();

        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect();

        // The session store swallows a refused insert, so the row is what tells.
        $this->assertSame(now()->getTimestamp(), (int) DB::table('sessions')->where('user_id', $member->getKey())->value('last_activity'));
    }
}
