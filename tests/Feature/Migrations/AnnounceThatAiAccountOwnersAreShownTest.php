<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Features\AiAccount\OwnerDisclosure;
use App\Models\Member;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AnnounceThatAiAccountOwnersAreShownTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_23_000002_announce_that_ai_account_owners_are_shown.php');
    }

    public function test_each_owner_gets_one_notification_and_owners_show_after_fourteen_full_days(): void
    {
        $this->travelTo('2026-12-24 15:30:00');
        [$owner, $other, $person] = Member::factory()->count(3)->create()->all();
        Member::factory()->count(2)->aiAccount($owner)->create();
        Member::factory()->aiAccount($other)->create();

        $this->migration()->up();
        $this->travelTo('2026-12-30 09:00:00');
        $this->migration()->up();

        $this->assertSame('2027-01-08 00:00:00', OwnerDisclosure::pendingFrom()?->toDateTimeString());
        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame(1, $other->notifications()->count());
        $this->assertSame(0, $person->notifications()->count());
        $this->assertSame(2, DB::table('notifications')->count());

        $this->migration()->down();

        $this->assertNull(OwnerDisclosure::pendingFrom());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_a_site_without_ai_accounts_shows_owners_at_once(): void
    {
        Member::factory()->create();

        $this->migration()->up();

        $this->assertNull(OwnerDisclosure::pendingFrom());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    /** @return array<string, array{string, string}> */
    public static function surfaces(): array
    {
        return [
            'modern' => ['modern_default', '/member/config/ai'],
            'classic' => ['classic_default', '/member/config?category=ai'],
        ];
    }

    #[DataProvider('surfaces')]
    public function test_the_row_says_the_day_and_reading_the_list_spends_it(string $mode, string $list): void
    {
        config(['openpne.surface_mode' => $mode]);
        $this->travelTo('2026-12-24 15:30:00');
        $owner = Member::factory()->create();
        Member::factory()->aiAccount($owner)->create();
        $this->migration()->up();
        $row = $owner->notifications()->sole();
        $sentence = "From January 8, 2027, your name is shown as the owner on your AI accounts' profiles.";

        $feed = $this->actingAs($owner)->get('/notifications')->assertOk();
        $mode === 'classic_default'
            ? $feed->assertSee($sentence)
            : $feed->assertInertia(fn (AssertableInertia $page) => $page
                ->where('feed.data.0.label', $sentence)
                ->where('feed.data.0.contentKind', 'member')
                ->where('feed.data.0.actor.id', $owner->getKey()));
        $this->assertNull($row->refresh()->read_at);

        $this->get($list)->assertOk();
        $this->assertNotNull($row->refresh()->read_at);

        $row->markAsUnread();
        $this->post("/notifications/{$row->getKey()}/open")->assertRedirect('/member/config/ai');
        $this->assertNotNull($row->refresh()->read_at);
    }
}
