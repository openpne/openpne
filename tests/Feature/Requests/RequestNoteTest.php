<?php

namespace Tests\Feature\Requests;

use App\Features\Block\Actions\BlockMember;
use App\Features\Friend\Actions\AcceptFriendRequest;
use App\Features\Friend\Actions\CancelFriendRequest;
use App\Features\Friend\Actions\SendFriendRequest;
use App\Features\Group\Actions\AcceptAdminTransfer;
use App\Features\Group\Actions\CancelAdminTransfer;
use App\Features\Group\Actions\DropMember;
use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\Actions\QuitGroup;
use App\Features\Group\Actions\RejectAdminTransfer;
use App\Features\Group\Actions\RequestAdminTransfer;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\RequestNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RequestNoteTest extends TestCase
{
    use RefreshDatabase;

    private const NOTE = "Hi <b>there</b> & welcome\r\nsecond line";

    private const STORED = "Hi <b>there</b> & welcome\nsecond line";

    private const SHOWN = 'Hi &lt;b&gt;there&lt;/b&gt; &amp; welcome<br />'."\n".'second line';

    public function test_classic_friend_request_keeps_the_note_and_shows_it_to_the_target(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();

        $this->actingAs($alice)->get("/friend/link?id={$bob->getKey()}")
            ->assertOk()
            ->assertSee('name="friend_link[message]"', false)
            ->assertSee('id="friend_link_message"', false)
            ->assertSee('for="friend_link_message"', false);

        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey(), 'friend_link' => ['message' => self::NOTE]])
            ->assertSessionHasNoErrors();

        $this->assertSame(self::STORED, DB::table('friend_requests')->value('note'));
        $this->actingAs($bob)->get('/friend/requests')->assertOk()->assertSee(self::SHOWN, false);
        $this->actingAs($alice)->get('/friend/requests')->assertOk()->assertDontSee('second line');
    }

    public function test_modern_friend_request_sends_note_and_the_list_carries_it(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        [$alice, $bob] = Member::factory()->count(2)->create()->all();

        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey(), 'note' => "a\r\nb"])->assertSessionHasNoErrors();

        $this->actingAs($bob)->get('/friend/requests')
            ->assertInertia(fn ($page) => $page->component('friend/requests')->where('received.data.0.note', "a\nb"));
    }

    public function test_an_empty_note_is_stored_as_none(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();

        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey(), 'friend_link' => ['message' => '']]);

        $this->assertTrue($bob->hasPendingRequestFrom($alice));
        $this->assertNull(DB::table('friend_requests')->value('note'));
    }

    public function test_the_limit_counts_a_line_break_as_one_character_and_keeps_an_over_long_note_in_the_form(): void
    {
        [$alice, $bob, $carol] = Member::factory()->count(3)->create()->all();
        $fits = str_repeat('a', RequestNote::MAX_LENGTH - 2)."\r\na"; // mid-text, so TrimStrings cannot remove it first
        $over = str_repeat('b', RequestNote::MAX_LENGTH + 1);

        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey(), 'friend_link' => ['message' => $fits]])
            ->assertSessionHasNoErrors();
        $this->assertTrue($bob->hasPendingRequestFrom($alice));

        $this->actingAs($alice)->post('/friend/link', ['target_id' => $carol->getKey(), 'friend_link' => ['message' => $over]])
            ->assertStatus(422)
            ->assertSee($over)
            ->assertSee('class="error"', false);
        $this->assertFalse($carol->hasPendingRequestFrom($alice));
    }

    public function test_modern_over_long_note_answers_on_the_note_key(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        [$alice, $bob] = Member::factory()->count(2)->create()->all();

        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey(), 'note' => str_repeat('b', RequestNote::MAX_LENGTH + 1)])
            ->assertSessionHasErrors('note');
    }

    public function test_a_crossing_request_that_links_at_once_keeps_no_note(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($bob, $alice);

        app(SendFriendRequest::class)($alice, $bob, 'never kept');

        $this->assertTrue($alice->fresh()->isFriendsWith($bob));
        $this->assertSame(0, DB::table('friend_requests')->count());
    }

    public function test_the_notification_center_reads_the_note_from_the_pending_request_only(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob, self::STORED);

        $this->actingAs($bob)->get('/notifications/center')->assertOk()->assertSee(self::SHOWN, false);
        $this->assertNoteNotInNotifications();

        app(CancelFriendRequest::class)($alice, $bob);
        $this->actingAs($bob)->get('/notifications/center')->assertDontSee('second line');
    }

    public function test_an_answered_or_blocked_friend_request_takes_its_note_away(): void
    {
        [$alice, $bob, $carol] = Member::factory()->count(3)->create()->all();
        app(SendFriendRequest::class)($alice, $bob, 'from alice');
        app(SendFriendRequest::class)($carol, $bob, 'from carol');

        app(AcceptFriendRequest::class)($bob, $alice);
        app(BlockMember::class)($bob, $carol);

        $this->assertSame(0, DB::table('friend_requests')->whereNotNull('note')->count());
        $this->actingAs($bob)->get('/friend/requests')->assertDontSee('from alice')->assertDontSee('from carol');
    }

    public function test_classic_join_offers_the_field_only_for_approval_groups_and_keeps_the_note(): void
    {
        [$group, $admin] = $this->groupWith(GroupRole::Admin, JoinPolicy::Approval);
        [$open] = $this->groupWith(GroupRole::Admin, JoinPolicy::Open);
        $member = Member::factory()->create();

        $this->actingAs($member)->get("/groups/{$group->getKey()}/join")->assertSee('name="community_join[message]"', false);
        $this->actingAs($member)->get("/groups/{$open->getKey()}/join")->assertDontSee('community_join[message]', false);

        $this->actingAs($member)->post("/groups/{$group->getKey()}/join", ['community_join' => ['message' => self::NOTE]]);
        $this->actingAs($member)->post("/groups/{$open->getKey()}/join", ['community_join' => ['message' => 'not kept']]);

        $this->assertSame(self::STORED, DB::table('group_join_requests')->value('note'));
        $this->assertSame(1, DB::table('group_join_requests')->count());
        $this->actingAs($admin)->get("/groups/{$group->getKey()}/members/pending")->assertOk()->assertSee(self::SHOWN, false);
        $this->assertNoteNotInNotifications();
    }

    public function test_modern_pending_list_carries_the_note_to_the_admin(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        [$group, $admin] = $this->groupWith(GroupRole::Admin, JoinPolicy::Approval);
        $member = Member::factory()->create();

        $this->actingAs($member)->post("/groups/{$group->getKey()}/join", ['note' => 'please'])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get("/groups/{$group->getKey()}/members/pending")
            ->assertInertia(fn ($page) => $page->component('community/pending')->where('applicants.data.0.note', 'please'));
    }

    public function test_a_block_either_way_hides_a_join_note_but_keeps_the_request(): void
    {
        [$group, $admin] = $this->groupWith(GroupRole::Admin, JoinPolicy::Approval);
        [$blocked, $blocker, $plain] = Member::factory()->count(3)->create()->all();
        app(JoinGroup::class)($blocked, $group, 'note from blocked');
        app(JoinGroup::class)($blocker, $group, 'note from blocker');
        app(JoinGroup::class)($plain, $group, 'note from plain');
        app(BlockMember::class)($admin, $blocked);
        app(BlockMember::class)($blocker, $admin);

        $this->actingAs($admin)->get("/groups/{$group->getKey()}/members/pending")
            ->assertOk()
            ->assertSee($blocked->name)->assertSee($blocker->name)
            ->assertDontSee('note from blocked')->assertDontSee('note from blocker')
            ->assertSee('note from plain');
    }

    public function test_a_sub_admin_sees_no_join_note(): void
    {
        [$group, , $sub] = $this->groupWith([GroupRole::Admin, GroupRole::SubAdmin], JoinPolicy::Approval);
        app(JoinGroup::class)(Member::factory()->create(), $group, 'admin only');

        $this->actingAs($sub)->get("/groups/{$group->getKey()}/members/pending")->assertNotFound();
        $this->actingAs($sub)->get("/groups/{$group->getKey()}/members/manage")->assertDontSee('admin only');
    }

    public function test_classic_transfer_form_keeps_the_note_and_only_the_nominee_reads_it(): void
    {
        [$group, $admin, $sub, $nominee, $other] = $this->groupWith([GroupRole::Admin, GroupRole::SubAdmin, GroupRole::Member, GroupRole::Member]);

        $this->actingAs($admin)->get("/groups/{$group->getKey()}/members/transfer?member_id={$nominee->getKey()}")
            ->assertOk()->assertSee('name="admin_request[message]"', false);
        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer", [
            'member_id' => $nominee->getKey(),
            'admin_request' => ['message' => self::NOTE],
        ])->assertSessionHasNoErrors();

        $this->actingAs($nominee)->get("/groups/{$group->getKey()}")->assertOk()->assertSee(self::SHOWN, false);
        foreach ([$admin, $sub, $other] as $viewer) {
            $this->actingAs($viewer)->get("/groups/{$group->getKey()}")->assertOk()->assertDontSee('second line');
        }
        $this->assertArrayNotHasKey('pending_admin_note', $group->fresh()->toArray());
        $this->assertNoteNotInNotifications();
    }

    public function test_modern_group_home_passes_the_transfer_note_to_the_nominee_only(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        [$group, $admin, $sub, $nominee] = $this->groupWith([GroupRole::Admin, GroupRole::SubAdmin, GroupRole::Member]);

        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer", ['member_id' => $nominee->getKey(), 'note' => 'over to you'])
            ->assertSessionHasNoErrors();

        $this->actingAs($nominee)->get("/groups/{$group->getKey()}")
            ->assertInertia(fn ($page) => $page->where('transferNote', 'over to you'));
        foreach ([$admin, $sub] as $viewer) {
            $this->actingAs($viewer)->get("/groups/{$group->getKey()}")
                ->assertInertia(fn ($page) => $page->where('transferNote', null))
                ->assertDontSee('over to you');
        }
    }

    /** @return iterable<string, array{0: bool}> */
    public static function blockDirections(): iterable
    {
        yield 'nominee blocks admin' => [true];
        yield 'admin blocks nominee' => [false];
    }

    #[DataProvider('blockDirections')]
    public function test_a_block_between_admin_and_nominee_hides_the_transfer_note(bool $nomineeBlocks): void
    {
        [$group, $admin, $nominee] = $this->groupWith([GroupRole::Admin, GroupRole::Member]);
        app(RequestAdminTransfer::class)($admin, $group, $nominee, 'hidden by block');
        $nomineeBlocks ? app(BlockMember::class)($nominee, $admin) : app(BlockMember::class)($admin, $nominee);

        $this->actingAs($nominee)->get("/groups/{$group->getKey()}")->assertOk()->assertDontSee('hidden by block');
    }

    public function test_notes_meant_for_someone_else_or_another_group_stay_out(): void
    {
        [$alice, $bob, $carol] = Member::factory()->count(3)->create()->all();
        app(SendFriendRequest::class)($alice, $bob, 'for bob');
        app(SendFriendRequest::class)($alice, $carol, 'for carol');
        [$mine, $admin] = $this->groupWith(GroupRole::Admin, JoinPolicy::Approval);
        [$other] = $this->groupWith(GroupRole::Admin, JoinPolicy::Approval);
        app(JoinGroup::class)($alice, $mine, 'to mine');
        app(JoinGroup::class)($alice, $other, 'to the other');

        $this->actingAs($bob)->get('/notifications/center')->assertSee('for bob')->assertDontSee('for carol');
        $this->actingAs($admin)->get("/groups/{$mine->getKey()}/members/pending")->assertSee('to mine')->assertDontSee('to the other');
    }

    public function test_a_new_transfer_request_rewrites_the_note(): void
    {
        [$group, $admin, $first, $second] = $this->groupWith([GroupRole::Admin, GroupRole::Member, GroupRole::Member]);
        app(RequestAdminTransfer::class)($admin, $group, $first, 'for the first');

        app(RequestAdminTransfer::class)($admin, $group, $second);

        $this->assertNull($group->fresh()->pending_admin_note);
    }

    /** @return iterable<string, array{0: callable(Group, Member, Member): void}> */
    public static function transferEnds(): iterable
    {
        yield 'accept' => [fn (Group $g, Member $admin, Member $nominee) => app(AcceptAdminTransfer::class)($nominee, $g)];
        yield 'reject' => [fn (Group $g, Member $admin, Member $nominee) => app(RejectAdminTransfer::class)($nominee, $g)];
        yield 'cancel' => [fn (Group $g, Member $admin, Member $nominee) => app(CancelAdminTransfer::class)($admin, $g, $nominee)];
        yield 'quit' => [fn (Group $g, Member $admin, Member $nominee) => app(QuitGroup::class)($nominee, $g)];
        yield 'drop' => [fn (Group $g, Member $admin, Member $nominee) => app(DropMember::class)($admin, $g, $nominee)];
        yield 'withdraw' => [fn (Group $g, Member $admin, Member $nominee) => app(WithdrawMember::class)($nominee)];
    }

    #[DataProvider('transferEnds')]
    public function test_the_transfer_note_ends_with_the_request(callable $end): void
    {
        [$group, $admin, $nominee] = $this->groupWith([GroupRole::Admin, GroupRole::Member]);
        app(RequestAdminTransfer::class)($admin, $group, $nominee, 'a note');

        $end($group, $admin, $nominee);

        $this->assertNull($group->fresh()->pending_admin_note);
    }

    public function test_a_sub_admin_leaving_leaves_the_note_alone(): void
    {
        Member::factory()->create(); // the primary member, who cannot withdraw
        [$group, $admin, $subAdmin, $nominee] = $this->groupWith([GroupRole::Admin, GroupRole::SubAdmin, GroupRole::Member]);
        app(RequestAdminTransfer::class)($admin, $group, $nominee, 'still here');

        app(WithdrawMember::class)($subAdmin);

        $this->assertSame('still here', $group->fresh()->pending_admin_note);
    }

    public function test_an_admin_leaving_takes_their_note_but_not_the_nomination(): void
    {
        Member::factory()->create(); // the primary member, who cannot withdraw
        // The member who joined first succeeds the admin, so the nominee stays a plain member under someone new.
        [$group, $admin, $successor, $nominee] = $this->groupWith([GroupRole::Admin, GroupRole::Member, GroupRole::Member]);
        app(RequestAdminTransfer::class)($admin, $group, $nominee, 'from the old admin');
        app(BlockMember::class)($nominee, $admin);

        app(WithdrawMember::class)($admin);

        $fresh = $group->fresh();
        $this->assertSame($nominee->getKey(), $fresh->pending_admin_member_id);
        $this->assertNull($fresh->pending_admin_note);
        $this->assertSame(GroupRole::Admin, GroupMembership::roleOf($group, $successor));
        $this->actingAs($nominee)->get("/groups/{$group->getKey()}")->assertOk()->assertDontSee('from the old admin');
    }

    public function test_classic_forms_come_back_with_the_draft_and_the_limit_when_a_repeat_is_refused(): void
    {
        config(['openpne.throttle.request_repeat' => 1]);
        [$group, $admin, $nominee] = $this->groupWith([GroupRole::Admin, GroupRole::Member]);
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        [$approval] = $this->groupWith(GroupRole::Admin, JoinPolicy::Approval);
        $forms = [
            ["/friend/link?id={$bob->getKey()}", '/friend/link', ['target_id' => $bob->getKey()], 'friend_link', 'page_friend_link', $alice, fn () => $this->actingAs($alice)->post('/friend/cancel', ['target_id' => $bob->getKey()])],
            ["/groups/{$approval->getKey()}/join", "/groups/{$approval->getKey()}/join", [], 'community_join', 'page_community_join', $alice, fn () => $this->actingAs($alice)->post("/groups/{$approval->getKey()}/join/cancel")],
            ["/groups/{$group->getKey()}/members/transfer?member_id={$nominee->getKey()}", "/groups/{$group->getKey()}/members/transfer", ['member_id' => $nominee->getKey()], 'admin_request', 'page_community_changeAdminRequest', $admin, fn () => $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer/cancel", ['member_id' => $nominee->getKey()])],
        ];

        foreach ($forms as [$form, $action, $fields, $name, $bodyId, $actor, $withdraw]) {
            $this->actingAs($actor)->post($action, $fields + [$name => ['message' => 'first']])->assertSessionHasNoErrors();
            $withdraw();

            $this->actingAs($actor)->post($action, $fields + [$name => ['message' => 'second draft']])
                ->assertStatus(422)
                ->assertSee('<body id="'.$bodyId.'"', false)
                ->assertSee("id=\"{$name}_message\"", false)
                ->assertSee('second draft')
                ->assertSee('role="alert"', false)
                ->assertSessionMissing('_old_input')
                ->assertSessionMissing('error');
            $this->actingAs($actor)->get($form)->assertOk()->assertDontSee('second draft');
        }
    }

    public function test_an_over_long_note_is_answered_on_its_own_form_and_kept_out_of_the_session(): void
    {
        [$alice, $bob, $carol] = Member::factory()->count(3)->create()->all();

        $this->actingAs($alice)->from("/friend/link?id={$carol->getKey()}")
            ->post('/friend/link', ['target_id' => $bob->getKey(), 'friend_link' => ['message' => str_repeat('b', RequestNote::MAX_LENGTH + 1)]])
            ->assertStatus(422)
            ->assertSee($bob->name)
            ->assertSessionMissing('_old_input');
        $this->actingAs($alice)->get("/friend/link?id={$carol->getKey()}")->assertOk()->assertDontSee('bbbb')->assertDontSee('class="error"', false);
    }

    public function test_a_refused_note_answers_as_the_form_itself_would_for_a_blocked_or_already_asked_member(): void
    {
        [$alice, $bob, $carol] = Member::factory()->count(3)->create()->all();
        app(BlockMember::class)($bob, $alice);
        app(SendFriendRequest::class)($alice, $carol, null);
        $over = ['friend_link' => ['message' => str_repeat('b', RequestNote::MAX_LENGTH + 1)]];

        $this->actingAs($alice)->get("/friend/link?id={$bob->getKey()}")->assertNotFound();
        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey()] + $over)->assertNotFound();
        $this->actingAs($alice)->get("/friend/link?id={$carol->getKey()}")->assertRedirect(route('friend.requests'));
        $this->actingAs($alice)->post('/friend/link', ['target_id' => $carol->getKey()] + $over)->assertRedirect(route('friend.requests'));
    }

    public function test_a_note_that_is_not_text_is_refused_without_being_shown_back(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();

        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey(), 'friend_link' => ['message' => ['smuggled']]])
            ->assertStatus(422)
            ->assertDontSee('smuggled');
        $this->assertFalse($bob->hasPendingRequestFrom($alice));
    }

    public function test_modern_refusals_return_to_where_the_dialog_was(): void
    {
        config(['openpne.surface_mode' => 'modern_default', 'openpne.throttle.request_repeat' => 1]);
        [$group, $admin, $nominee] = $this->groupWith([GroupRole::Admin, GroupRole::Member]);
        $manage = "/groups/{$group->getKey()}/members/manage?page=2";
        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer", ['member_id' => $nominee->getKey()]);
        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer/cancel", ['member_id' => $nominee->getKey()]);

        $this->actingAs($admin)->from('https://elsewhere.example/')->post("/groups/{$group->getKey()}/members/transfer", ['member_id' => $nominee->getKey(), 'page' => 2, 'note' => 'again'])
            ->assertRedirect($manage)
            ->assertSessionHas('error')
            ->assertSessionMissing('_old_input');

        [$approval] = $this->groupWith(GroupRole::Admin, JoinPolicy::Approval);
        $this->actingAs($nominee)->post("/groups/{$approval->getKey()}/join", ['note' => str_repeat('b', RequestNote::MAX_LENGTH + 1)])
            ->assertRedirect("/groups/{$approval->getKey()}")
            ->assertSessionHasErrors('note')
            ->assertSessionMissing('_old_input');
    }

    private function assertNoteNotInNotifications(): void
    {
        $this->assertSame(0, DB::table('notifications')->where('data', 'like', '%second line%')->count());
        $this->assertSame(0, DB::table('notifications')->where('data', 'like', '%welcome%')->count());
    }

    /**
     * @param  GroupRole|list<GroupRole>  $roles
     * @return list<mixed>
     */
    private function groupWith(GroupRole|array $roles, JoinPolicy $policy = JoinPolicy::Approval): array
    {
        $group = Group::factory()->create(['register_policy' => $policy]);
        $out = [$group];

        foreach (is_array($roles) ? $roles : [$roles] as $role) {
            $member = Member::factory()->create();
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'role' => $role]);
            $out[] = $member;
        }

        return $out;
    }
}
