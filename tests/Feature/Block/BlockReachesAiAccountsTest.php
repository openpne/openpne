<?php

declare(strict_types=1);

namespace Tests\Feature\Block;

use App\Features\Block\Actions\BlockMember;
use App\Features\Block\Actions\UnblockMember;
use App\Features\Block\BlockLookup;
use App\Features\Member\Queries\SearchMembers;
use App\Features\Member\Queries\VisibleSelfIntroductions;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Support\SnsSettingKey;
use App\Support\ViewerRelations;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/** See docs/internals/feature-modules.md, "Authorization and visibility". */
class BlockReachesAiAccountsTest extends TestCase
{
    use RefreshDatabase;

    private Member $blocker;

    private Member $blocked;

    private Member $blockedAi;

    /** @var array<string, Member> */
    private array $everyone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->blocker = Member::factory()->create();
        $this->blocked = Member::factory()->create();
        $this->blockedAi = Member::factory()->aiAccount($this->blocked)->create();
        $stranger = Member::factory()->create();

        $this->everyone = [
            'blocker' => $this->blocker,
            "blocker's AI" => Member::factory()->aiAccount($this->blocker)->create(),
            'blocked' => $this->blocked,
            "blocked's AI" => $this->blockedAi,
            'stranger' => $stranger,
            "stranger's AI" => Member::factory()->aiAccount($stranger)->create(),
        ];
    }

    public function test_every_form_of_the_rule_gives_the_same_answer_for_every_pair(): void
    {
        (new BlockMember)($this->blocker, $this->blocked);
        // An account made after the block is covered like the one before it.
        $this->everyone["blocked's later AI"] = Member::factory()->aiAccount($this->blocked)->create();
        $covered = ['blocked', "blocked's AI", "blocked's later AI"];
        $this->everyone["blocker's later AI"] = Member::factory()->aiAccount($this->blocker)->create();
        $blocking = ['blocker', "blocker's AI", "blocker's later AI"];

        foreach ($this->everyone as $ownerName => $owner) {
            foreach ($this->everyone as $viewerName => $viewer) {
                if ($owner->is($viewer)) {
                    continue;
                }

                $pair = "{$ownerName} / {$viewerName}";
                // The blocker's AI account blocks whoever the blocker does.
                $blocks = in_array($ownerName, $blocking, true) && in_array($viewerName, $covered, true);
                $between = $blocks || (in_array($viewerName, $blocking, true) && in_array($ownerName, $covered, true));

                ViewerRelations::flush();
                $this->assertSame($blocks, BlockLookup::ownerBlocksViewer($owner, $viewer), "row: {$pair}");
                app(ViewerRelations::class)->warmBlocks($viewer, [$owner->getKey()]);
                $this->assertSame($blocks, BlockLookup::ownerBlocksViewer($owner, $viewer), "bulk: {$pair}");
                ViewerRelations::flush();
                app(ViewerRelations::class)->warmEveryBlockOf($viewer);
                $this->assertSame($blocks, BlockLookup::ownerBlocksViewer($owner, $viewer), "every block: {$pair}");

                $listed = Member::query()->whereKey($owner->getKey());
                BlockLookup::excludeOwnersBlockingViewer($listed->getQuery(), $viewer, 'members.id');
                $this->assertSame(! $blocks, $listed->exists(), "feed filter: {$pair}");

                $this->assertSame($between, BlockLookup::hasAnyBlockBetween($owner, $viewer), "between: {$pair}");
                $reached = Member::query()->whereKey($owner->getKey());
                BlockLookup::excludeBlockedBetween($reached->getQuery(), $viewer, 'members.id');
                $this->assertSame(! $between, $reached->exists(), "audience filter: {$pair}");
            }
        }
    }

    public function test_an_owner_who_blocks_one_of_their_ai_accounts_blocks_it_alone(): void
    {
        $account = $this->everyone["blocker's AI"];
        $sibling = Member::factory()->aiAccount($this->blocker)->create();
        (new BlockMember)($this->blocker, $account);
        $members = [$this->blocker, $account, $sibling];

        foreach ($members as $owner) {
            foreach ($members as $viewer) {
                $blocks = $owner->is($this->blocker) && $viewer->is($account);
                $between = $blocks || ($viewer->is($this->blocker) && $owner->is($account));

                ViewerRelations::flush();
                $this->assertSame($blocks, BlockLookup::ownerBlocksViewer($owner, $viewer));
                app(ViewerRelations::class)->warmBlocks($viewer, [$owner->getKey()]);
                $this->assertSame($blocks, BlockLookup::ownerBlocksViewer($owner, $viewer));
                ViewerRelations::flush();
                app(ViewerRelations::class)->warmEveryBlockOf($viewer);
                $this->assertSame($blocks, BlockLookup::ownerBlocksViewer($owner, $viewer));

                $listed = Member::query()->whereKey($owner->getKey());
                BlockLookup::excludeOwnersBlockingViewer($listed->getQuery(), $viewer, 'members.id');
                $this->assertSame(! $blocks, $listed->exists());

                $this->assertSame($between, BlockLookup::hasAnyBlockBetween($owner, $viewer));
                $reached = Member::query()->whereKey($owner->getKey());
                BlockLookup::excludeBlockedBetween($reached->getQuery(), $viewer, 'members.id');
                $this->assertSame(! $between, $reached->exists());
            }
        }
    }

    public function test_a_member_with_no_block_either_way_adds_no_condition(): void
    {
        (new BlockMember)($this->blocker, $this->blocked);
        $query = Member::query();
        BlockLookup::excludeBlockedBetween($query, $this->everyone['stranger'], 'members.id');

        $this->assertSame([], $query->getQuery()->wheres);
        $this->assertCount(count($this->everyone), $query->get());
    }

    public function test_a_block_on_an_ai_account_stops_at_that_account(): void
    {
        $sibling = Member::factory()->aiAccount($this->blocked)->create();
        (new BlockMember)($this->blocker, $this->blockedAi);

        $this->assertTrue(BlockLookup::ownerBlocksViewer($this->blocker, $this->blockedAi));
        $this->assertFalse(BlockLookup::ownerBlocksViewer($this->blocker, $this->blocked));
        $this->assertFalse(BlockLookup::ownerBlocksViewer($this->blocker, $sibling));
        $this->assertFalse(BlockLookup::hasAnyBlockBetween($this->blocker, $sibling));
    }

    public function test_a_block_made_by_an_ai_account_is_not_its_owners(): void
    {
        $blockersAi = $this->everyone["blocker's AI"];
        $sibling = Member::factory()->aiAccount($this->blocker)->create();
        (new BlockMember)($blockersAi, $this->blocked);

        $this->assertTrue(BlockLookup::ownerBlocksViewer($blockersAi, $this->blockedAi));
        $this->assertFalse(BlockLookup::ownerBlocksViewer($this->blocker, $this->blocked));
        $this->assertFalse(BlockLookup::ownerBlocksViewer($sibling, $this->blocked));
        $this->assertFalse(BlockLookup::hasAnyBlockBetween($this->blocked, $sibling));
    }

    public function test_the_member_an_owner_blocked_neither_writes_to_the_owners_ai_account_nor_opens_its_page(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureDirectMessageEnabled, true);
        $blockersAi = $this->everyone["blocker's AI"];
        $this->actingAs($this->blocked, 'member');

        $this->postJson('/messages/'.$blockersAi->getKey(), ['body' => 'hello'])->assertCreated();
        $this->get('/member/'.$blockersAi->getKey())->assertOk();

        (new BlockMember)($this->blocker, $this->blocked);
        ViewerRelations::flush();

        $this->postJson('/messages/'.$blockersAi->getKey(), ['body' => 'hello again'])->assertUnprocessable();
        $this->postJson('/messages/'.$this->blocker->getKey(), ['body' => 'hello again'])->assertUnprocessable();
        $this->get('/member/'.$blockersAi->getKey())->assertNotFound();
        $this->assertSame(1, DB::table('direct_messages')->count());
    }

    public function test_each_of_two_rows_holds_until_it_is_lifted_itself(): void
    {
        (new BlockMember)($this->blocker, $this->blocked);
        (new BlockMember)($this->blocker, $this->blockedAi);

        (new UnblockMember)($this->blocker, $this->blocked);
        $this->assertFalse(BlockLookup::ownerBlocksViewer($this->blocker, $this->blocked));
        $this->assertTrue(BlockLookup::ownerBlocksViewer($this->blocker, $this->blockedAi));

        (new UnblockMember)($this->blocker, $this->blockedAi);
        $this->assertFalse(BlockLookup::ownerBlocksViewer($this->blocker, $this->blockedAi));
    }

    public function test_a_model_read_without_its_owner_column_is_still_covered(): void
    {
        (new BlockMember)($this->blocker, $this->blocked);
        $narrow = Member::query()->select('id', 'email')->findOrFail($this->blockedAi->getKey());

        $this->assertTrue(BlockLookup::ownerBlocksViewer($this->blocker, $narrow));
        $this->assertTrue(BlockLookup::hasAnyBlockBetween($narrow, $this->blocker));
    }

    public function test_the_member_gate_search_and_introductions_follow_it(): void
    {
        $bio = Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea']);
        MemberProfile::factory()->create([
            'member_id' => $this->blocker->getKey(), 'profile_id' => $bio->getKey(),
            'value' => 'Hello', 'visibility' => Visibility::Members,
        ]);
        $id = (int) $this->blocker->getKey();
        $sees = function () use ($id): array {
            $viewer = $this->blockedAi->fresh();

            return [
                Gate::forUser($viewer)->allows('access', $this->blocker),
                app(SearchMembers::class)($viewer, '', [], [])->contains('id', $id),
                isset(app(VisibleSelfIntroductions::class)($viewer, [$id])[$id]),
            ];
        };

        $this->assertSame([true, true, true], $sees());

        (new BlockMember)($this->blocker, $this->blocked);
        $this->assertSame([false, false, false], $sees());

        (new UnblockMember)($this->blocker, $this->blocked);
        $this->assertSame([true, true, true], $sees());
    }

    public function test_blocking_an_owner_severs_the_friend_graph_with_their_ai_accounts(): void
    {
        $stranger = $this->everyone["stranger's AI"];
        foreach ([$this->blockedAi, $stranger] as $target) {
            DB::table('friend_requests')->insert([
                'requester_id' => $this->blocker->getKey(), 'target_id' => $target->getKey(), 'created_at' => now(),
            ]);
            DB::table('friendships')->insert([
                ['member_id' => $this->blocker->getKey(), 'friend_id' => $target->getKey(), 'created_at' => now()],
                ['member_id' => $target->getKey(), 'friend_id' => $this->blocker->getKey(), 'created_at' => now()],
            ]);
        }

        (new BlockMember)($this->blocker, $this->blocked);

        $this->assertSame([$stranger->getKey()], DB::table('friend_requests')->pluck('target_id')->all());
        $this->assertSame(0, DB::table('friendships')->where('member_id', $this->blockedAi->getKey())->orWhere('friend_id', $this->blockedAi->getKey())->count());
        $this->assertSame(2, DB::table('friendships')->count());
    }

    public function test_blocking_severs_the_friend_graph_of_the_blockers_ai_accounts_with_the_blocked(): void
    {
        $blockersAi = $this->everyone["blocker's AI"];
        $stranger = $this->everyone['stranger'];
        foreach ([$this->blocked, $stranger] as $friend) {
            DB::table('friendships')->insert([
                ['member_id' => $blockersAi->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
                ['member_id' => $friend->getKey(), 'friend_id' => $blockersAi->getKey(), 'created_at' => now()],
            ]);
        }
        DB::table('friend_requests')->insert([
            'requester_id' => $this->blockedAi->getKey(), 'target_id' => $blockersAi->getKey(), 'created_at' => now(),
        ]);

        (new BlockMember)($this->blocker, $this->blocked);

        $this->assertSame(0, DB::table('friend_requests')->count());
        $this->assertSame([$stranger->getKey()], DB::table('friendships')->where('member_id', $blockersAi->getKey())->pluck('friend_id')->all());
        $this->assertSame(2, DB::table('friendships')->count());
    }

    public function test_the_block_list_pages_work_on_the_members_own_rows(): void
    {
        (new BlockMember)($this->blocker, $this->blocked);
        $this->actingAs($this->blocker);

        // Covered through the owner, but not a row of its own: there is nothing to lift, and it can be added.
        $this->get("/block/remove/{$this->blockedAi->getKey()}")->assertNotFound();
        $this->get("/block/add?id={$this->blockedAi->getKey()}")->assertOk();
        $this->get("/block/remove/{$this->blocked->getKey()}")->assertOk();
        $this->get("/block/add?id={$this->blocked->getKey()}")->assertNotFound();
    }
}
