<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Models\KnownBrowser;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AddBrowserRecordedAtToMembersTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_a_member_with_a_browser_on_record_has_had_a_first_one(): void
    {
        $migration = require database_path('migrations/2026_12_24_000002_add_browser_recorded_at_to_members.php');
        $migration->down();
        $with = Member::factory()->create();
        $without = Member::factory()->create();
        KnownBrowser::create(['member_id' => $with->getKey(), 'token_hash' => str_repeat('a', 64), 'last_used_at' => now()->getTimestamp()]);

        $migration->up();

        $this->assertNotNull($with->refresh()->browser_recorded_at);
        $this->assertNull($without->refresh()->browser_recorded_at);
        $this->assertNull(KnownBrowser::sole()->unmailed_at);
    }
}
