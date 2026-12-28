<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Features\AiAccount\OwnerDisclosure;
use App\Features\Block\Actions\BlockMember;
use App\Features\Profile\ProfileVisibilityPolicy;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ReadMemberProfileTool;
use App\Models\Gadget;
use App\Models\Member;
use App\Services\GadgetService;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Database\Seeders\GadgetSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** See docs/internals/member-profile.md, "The owner of an AI account". */
class OwnerDisclosureTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $aiAccount;

    private Member $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->owner = Member::factory()->create(['name' => 'Olive <Owner>']);
        $this->aiAccount = Member::factory()->aiAccount($this->owner)->create(['name' => 'Helper']);
        $this->viewer = Member::factory()->create();
    }

    private function assertModernOwner(?Member $owner, ?Member $viewer, ?Member $subject = null): void
    {
        $request = $viewer === null ? $this : $this->actingAs($viewer);
        $request->get('/member/'.($subject ?? $this->aiAccount)->getKey())
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.aiOwner', $owner === null ? null : ['id' => $owner->getKey(), 'name' => $owner->name]));
    }

    private function waitUntil(string $day): void
    {
        DB::table('sns_settings')->insert(['key' => OwnerDisclosure::SHOWN_FROM_KEY, 'value' => $day]);
    }

    public function test_modern_names_the_owner_of_an_ai_account_and_nobody_for_a_person(): void
    {
        $this->assertModernOwner($this->owner, $this->viewer);
        $this->assertModernOwner(null, $this->viewer, $this->owner);
    }

    public function test_classic_names_the_owner_in_the_profile_box_and_on_the_page_without_gadgets(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->seed(GadgetSeeder::class);
        app(GadgetService::class)->clearCache();
        $link = '<a href="'.route('member.profile.show', $this->owner).'">Olive &lt;Owner&gt;</a>';

        $this->actingAs($this->viewer)->get("/member/{$this->aiAccount->getKey()}")->assertOk()
            ->assertDontSee('id="member_profile"', false)
            ->assertSeeInOrder(['Nickname', 'Helper', '<th>Owner</th>', $link], false);
        $this->actingAs($this->viewer)->get("/member/{$this->owner->getKey()}")->assertOk()->assertDontSee('<th>Owner</th>', false);

        Gadget::query()->delete();
        app(GadgetService::class)->clearCache();

        $this->get("/member/{$this->aiAccount->getKey()}")->assertOk()->assertSee('id="member_profile"', false)->assertSee($link, false);
    }

    public function test_the_mcp_profile_tool_names_the_owner(): void
    {
        Sanctum::actingAs($this->viewer, [McpAbilities::READ]);

        OpenPneServer::tool(ReadMemberProfileTool::class, ['member_id' => $this->aiAccount->getKey()])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('member.owner', ['id' => $this->owner->getKey(), 'name' => 'Olive <Owner>'])->etc());
        OpenPneServer::tool(ReadMemberProfileTool::class, ['member_id' => $this->owner->getKey()])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('member.owner', null)->etc());
    }

    public function test_the_owners_block_closes_the_page_and_a_block_on_the_owner_leaves_the_name(): void
    {
        (new BlockMember)($this->owner, $this->viewer);
        $this->actingAs($this->viewer)->get("/member/{$this->aiAccount->getKey()}")->assertNotFound();
        $this->get("/member/{$this->owner->getKey()}")->assertNotFound();

        $other = Member::factory()->create();
        (new BlockMember)($other, $this->owner);
        $this->assertModernOwner($this->owner, $other);
    }

    public function test_a_suspended_owner_and_one_withdrawing_are_still_named(): void
    {
        $this->owner->forceFill(['is_login_rejected' => true, 'withdrawal_started_at' => now()])->save();

        $this->assertModernOwner($this->owner, $this->viewer);
    }

    public function test_a_guest_is_told_only_an_owner_whose_own_page_is_open_to_guests(): void
    {
        $this->setSnsSetting(SnsSettingKey::ProfileVisibilityPolicy, ProfileVisibilityPolicy::MemberChoice);
        $this->aiAccount->forceFill(['profile_visibility' => Visibility::Open])->save();
        $this->owner->forceFill(['profile_visibility' => Visibility::Members])->save();

        $this->assertModernOwner(null, null);
        config(['openpne.surface_mode' => 'classic_default']);
        $this->get("/member/{$this->aiAccount->getKey()}")->assertOk()->assertSee('id="member_profile"', false)->assertDontSee('Olive');
        $this->seed(GadgetSeeder::class);
        app(GadgetService::class)->clearCache();
        $this->get("/member/{$this->aiAccount->getKey()}")->assertOk()->assertDontSee('id="member_profile"', false)->assertDontSee('Olive');
        config(['openpne.surface_mode' => 'modern_default']);

        $this->owner->forceFill(['profile_visibility' => Visibility::Open])->save();

        $this->assertModernOwner($this->owner, null);
    }

    public function test_nobody_is_named_before_the_migration_that_announces_it_has_run(): void
    {
        $this->assertFileExists(database_path('migrations/'.OwnerDisclosure::MIGRATION.'.php'));
        DB::table('migrations')->where('migration', OwnerDisclosure::MIGRATION)->delete();

        $this->assertModernOwner(null, $this->viewer);
        $this->assertModernOwner(null, null);
    }

    public function test_nobody_is_named_by_a_page_the_migration_finishes_under(): void
    {
        DB::table('migrations')->where('migration', OwnerDisclosure::MIGRATION)->delete();
        $finished = false;
        DB::listen(function (QueryExecuted $query) use (&$finished): void {
            if (! $finished && array_intersect([OwnerDisclosure::MIGRATION, OwnerDisclosure::SHOWN_FROM_KEY], $query->bindings) !== []) {
                $finished = true;
                $this->waitUntil(now()->addDays(15)->utc()->toIso8601ZuluString());
                DB::table('migrations')->insert(['migration' => OwnerDisclosure::MIGRATION, 'batch' => 2]);
            }
        });

        $this->assertNull(OwnerDisclosure::ownerFor($this->viewer, $this->aiAccount));
        $this->assertTrue($finished);
        $this->assertNull(OwnerDisclosure::ownerFor($this->viewer, $this->aiAccount));
    }

    public function test_an_owner_whose_row_goes_while_the_page_is_read_is_left_out(): void
    {
        $this->setSnsSetting(SnsSettingKey::ProfileVisibilityPolicy, ProfileVisibilityPolicy::Web);
        $this->aiAccount->setRelation('owner', null);

        $this->assertNull(OwnerDisclosure::ownerFor(null, $this->aiAccount));
        $this->assertNull(OwnerDisclosure::ownerFor($this->viewer, $this->aiAccount));
    }

    public function test_nobody_is_named_until_the_announced_day(): void
    {
        $day = now()->addDays(15)->startOfDay();
        $this->waitUntil($day->copy()->utc()->toIso8601ZuluString());

        $this->travelTo($day->copy()->subSecond());
        $this->assertModernOwner(null, $this->viewer);
        $this->assertModernOwner(null, $this->owner);
        $this->actingAs($this->owner)->get('/member/config/ai')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ownerShownFrom', $day->toDateString()));

        $this->travelTo($day);
        $this->assertModernOwner($this->owner, $this->viewer);
        $this->actingAs($this->owner)->get('/member/config/ai')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ownerShownFrom', null));
    }

    public function test_classic_opens_the_list_on_its_own_settings_page_and_shows_the_day_there(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->travelTo('2026-12-24 12:00:00');
        $this->waitUntil(now()->setDate(2027, 1, 8)->startOfDay()->utc()->toIso8601ZuluString());

        $this->followingRedirects()->actingAs($this->owner)->get('/member/config/ai')
            ->assertOk()
            ->assertSee('id="member_config_ai"', false)
            ->assertSee('From January 8, 2027, your name is shown');

        $this->travelTo('2027-01-08 00:00:00');
        $this->get('/member/config?category=ai')->assertOk()->assertDontSee('your name is shown');
    }

    public function test_the_list_address_keeps_a_flash_for_classic_and_answers_an_inertia_visit_itself(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);

        $this->followingRedirects()->actingAs($this->owner)->withSession(['status' => 'Kept message', '_flash' => ['old' => ['status'], 'new' => []]])
            ->get('/member/config/ai')->assertOk()->assertSee('Kept message');

        $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()])
            ->get('/member/config/ai')->assertOk()->assertJsonPath('component', 'member/config/ai/index');
    }
}
