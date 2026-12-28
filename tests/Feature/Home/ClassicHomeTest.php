<?php

namespace Tests\Feature\Home;

use App\Features\Group\GroupRole;
use App\Features\Home\HomeIssueSection;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Gadget;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\HomeIssue;
use App\Models\HomeIssueItem;
use App\Models\Member;
use App\Services\GadgetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ClassicHomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_member_sees_the_classic_home(): void
    {
        $member = Member::factory()->create(['name' => 'Hanako']);

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertSee('id="page_member_home"', false) // body-id hook
            ->assertSee('id="home_index"', false)
            ->assertSee('Hanako');
    }

    public function test_guest_at_root_is_redirected_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_root_is_the_front_page_when_the_default_surface_is_modern(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        // Were 06:00 to pass between the member and the page, the page would publish an issue with that member in it.
        $this->travelTo('2026-08-28 09:00:00');
        $member = Member::factory()->create();

        // Nothing has ever been published, and the front page is still a page.
        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('home/issue')->where('issue', null));
    }

    public function test_the_modern_front_page_carries_the_issue_that_was_published_last(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $this->travelTo('2026-08-28 09:00:00');
        $issue = HomeIssue::factory()->create();
        HomeIssueItem::factory()->forSource(Diary::factory()->create())->create([
            'home_issue_id' => $issue->getKey(),
            'section' => HomeIssueSection::Stories,
            'rank' => 1,
        ]);

        $this->actingAs(Member::factory()->create())->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('home/issue')
                ->where('issue.number', (int) $issue->number));
    }

    public function test_member_index_alias_redirects_to_root(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/member')->assertRedirect('/');
    }

    public function test_admin_transfer_nominee_sees_a_caution_linking_to_the_community(): void
    {
        $member = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Runners Club']);
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        $group->forceFill(['pending_admin_member_id' => $member->getKey()])->save();

        // The CI DB configures no gadgets, so this exercises the no-gadgets fallback branch (the
        // one that renders id="home_index"), where the caution must also appear.
        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertSee('id="home_index"', false)
            ->assertSee('Runners Club')
            ->assertSee(e(route('group.show', $group)), false);
    }

    public function test_admin_transfer_caution_also_renders_on_a_gadget_configured_home(): void
    {
        $member = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Runners Club']);
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        $group->forceFill(['pending_admin_member_id' => $member->getKey()])->save();

        // With a gadget configured, home takes the gadget-sections branch (contentTop seam), not the
        // no-gadgets fallback — the caution must render there too.
        Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'informationBox', 'sort_order' => 10]);
        app(GadgetService::class)->clearCache();

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertDontSee('id="home_index"', false)
            ->assertSee('Runners Club')
            ->assertSee(e(route('group.show', $group)), false);
    }

    public function test_cautions_end_the_first_information_box_wherever_it_stands(): void
    {
        $member = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Runners Club']);
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        $group->forceFill(['pending_admin_member_id' => $member->getKey()])->save();
        foreach (['contents' => 'Lower notice', 'top' => 'Upper notice'] as $zone => $text) {
            $gadget = Gadget::create(['context' => 'home', 'zone' => $zone, 'name' => 'informationBox', 'sort_order' => 10]);
            $gadget->configs()->create(['name' => 'value_markdown', 'value' => $text]);
        }
        app(GadgetService::class)->clearCache();

        $response = $this->actingAs($member)->get('/')->assertOk()
            ->assertSeeInOrder(['id="Top"', 'Upper notice', '<p class="caution">', 'id="Center"', 'Lower notice'], false);

        $this->assertSame(1, substr_count((string) $response->getContent(), '<p class="caution">'));
        $this->assertSame(2, substr_count((string) $response->getContent(), 'class="parts informationBox"'));
    }

    public function test_several_cautions_share_one_information_box(): void
    {
        $member = Member::factory()->create();
        foreach (['Runners Club', 'Cycling Club'] as $name) {
            $group = Group::factory()->create(['name' => $name]);
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
            $group->forceFill(['pending_admin_member_id' => $member->getKey()])->save();
        }

        $content = (string) $this->actingAs($member)->get('/')->assertOk()->getContent();

        // OpenPNE 3 hung every caution off the single informationBox body — one box, N lines.
        $this->assertSame(1, substr_count($content, 'class="parts informationBox"'));
        $this->assertSame(2, substr_count($content, '<p class="caution">'));
    }

    public function test_non_nominee_sees_no_admin_transfer_caution(): void
    {
        $member = Member::factory()->create();
        $nominee = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Runners Club']);
        $group->forceFill(['pending_admin_member_id' => $nominee->getKey()])->save();

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertDontSee(e(route('group.show', $group)), false);
    }

    public function test_unread_messages_and_friend_requests_each_add_a_caution(): void
    {
        $viewer = Member::factory()->create();
        $sender = Member::factory()->create();
        DB::table('friend_requests')->insert(['requester_id' => $sender->getKey(), 'target_id' => $viewer->getKey(), 'created_at' => now()]);
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey()]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $viewer->getKey()]);

        $content = (string) $this->actingAs($viewer)->get('/')->assertOk()->getContent();

        $this->assertSame(1, substr_count($content, 'class="parts informationBox"'));
        // The friend line is OpenPNE 3's `p.caution`; the message line is its own `ul > li` with the
        // star and an inner span — _unreadMessage.php never matched the others.
        $this->assertStringContainsString('<a href="'.e(route('friend.requests')).'">'.e(__('Check requests')).'</a>', $content);
        $this->assertStringContainsString('★<span class="caution">'.e(__('There are new :count messages!', ['count' => 1])).'</span>', $content);
        $this->assertStringContainsString('<a href="'.e(route('message.index')).'"><strong>'.e(__('Read messages')).'</strong></a>', $content);
    }

    public function test_cautions_keep_the_openpne3_order(): void
    {
        $viewer = Member::factory()->create();
        $sender = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'Runners Club']);
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $group->forceFill(['pending_admin_member_id' => $viewer->getKey()])->save();
        DB::table('friend_requests')->insert(['requester_id' => $sender->getKey(), 'target_id' => $viewer->getKey(), 'created_at' => now()]);
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey()]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $viewer->getKey()]);
        $administered = Group::factory()->approval()->create(['name' => 'Chess Club']);
        GroupMember::factory()->admin()->create(['group_id' => $administered->getKey(), 'member_id' => $viewer->getKey()]);
        DB::table('group_join_requests')->insert(['group_id' => $administered->getKey(), 'member_id' => $sender->getKey(), 'created_at' => now()]);

        $content = (string) $this->actingAs($viewer)->get('/')->assertOk()->getContent();

        // OpenPNE 3 sorted the customize attribute names: cautionAboutChangeAdminRequest,
        // cautionAboutCommunityMemberPre, cautionAboutFriendPre, then unreadMessage.
        $joinLine = strpos($content, 'Chess Club');
        $friendLine = strpos($content, e(route('friend.requests')));
        $messageLine = strpos($content, e(__('Read messages')));

        $this->assertGreaterThan(strpos($content, 'Runners Club'), $joinLine);
        $this->assertGreaterThan($joinLine, $friendLine);
        $this->assertGreaterThan($friendLine, $messageLine);
    }

    public function test_a_member_with_nothing_waiting_gets_no_information_box(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertDontSee('class="parts informationBox"', false);
    }

    /**
     * The cautions count the mailbox and the request list while the header badges count the
     * notification center's own rows, as OpenPNE 3's diverged too; what is pinned is that the
     * cautions keep asking layer 1.
     */
    public function test_the_cautions_count_the_mailbox_rather_than_the_notification_rows(): void
    {
        $viewer = Member::factory()->create();
        $senders = Member::factory()->count(3)->create();
        foreach ($senders as $sender) {
            DB::table('friend_requests')->insert(['requester_id' => $sender->getKey(), 'target_id' => $viewer->getKey(), 'created_at' => now()]);
        }
        foreach ($senders->take(2) as $sender) {
            $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey()]);
            DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $viewer->getKey()]);
        }

        $content = (string) $this->actingAs($viewer)->get('/')->assertOk()->getContent();

        $this->assertStringContainsString(e(__('There are new :count messages!', ['count' => 2])), $content);
        $this->assertStringContainsString(e(__("You've gotten :count %friend% requests", ['count' => 3])), $content);
        // No notification rows were written, so the center has nothing to badge.
        $this->assertStringNotContainsString('id="nc_icon', $content);
    }

    public function test_a_group_administrator_sees_a_join_request_caution_per_group(): void
    {
        $admin = Member::factory()->create();
        $quiet = Group::factory()->approval()->create(['name' => 'Quiet Club']);
        $busy = Group::factory()->approval()->create(['name' => 'Busy Club']);
        foreach ([$quiet, $busy] as $group) {
            GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $admin->getKey()]);
        }
        foreach (Member::factory()->count(2)->create() as $applicant) {
            DB::table('group_join_requests')->insert(['group_id' => $busy->getKey(), 'member_id' => $applicant->getKey(), 'created_at' => now()]);
        }

        $content = (string) $this->actingAs($admin)->get('/')->assertOk()->getContent();

        // OpenPNE 3 _cautionAboutCommunityMemberPre summed the requests into one line for the
        // confirmation center; each administered group with a queue is its own line here.
        $this->assertMatchesRegularExpression(
            '~<p class="caution">\s*'.preg_quote(e(__("You've gotten :count %community% joining requests", ['count' => 2])), '~')
            .'\s*<a href="'.preg_quote(e(route('group.members.pending', $busy)), '~').'">'.preg_quote(e(__('Check requests for :name', ['name' => 'Busy Club'])), '~').'</a>~',
            $content,
        );
        $this->assertStringNotContainsString('Quiet Club', $content);
    }

    public function test_only_the_administrator_reads_the_join_request_caution(): void
    {
        $group = Group::factory()->approval()->create(['name' => 'Busy Club']);
        $subAdmin = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $subAdmin->getKey(), 'role' => GroupRole::SubAdmin]);
        DB::table('group_join_requests')->insert(['group_id' => $group->getKey(), 'member_id' => Member::factory()->create()->getKey(), 'created_at' => now()]);

        // The approval page is Admin-only, so a sub-administrator gets no line pointing at a 403.
        $this->actingAs($subAdmin)->get('/')
            ->assertOk()
            ->assertDontSee('joining requests')
            ->assertDontSee('class="parts informationBox"', false);
    }
}
