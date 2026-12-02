<?php

namespace Tests\Feature\Modern;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\EmailChangeRequest;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\MfaResetRequest;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every member-facing canonical GET is asserted to render Inertia under surface_mode=modern_only, and
 * the classification test fails on a parameterless one that is neither covered nor consciously
 * allowlisted.
 */
class ModernOnlyCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** Canonical GET route names that render Classic under modern_only; empty is a valid state, and an entry here is a conscious allowlisting. */
    private const KNOWN_LEAKS = [];

    /**
     * Not pages: what a shell's or a form's own script fetches — a Classic HTML fragment, the Modern
     * shell's JSON counts, the compose form's mention candidates. None renders a surface, so there is
     * nothing here for modern_only to get wrong.
     */
    private const FRAGMENTS = [
        'notifications.center', 'notifications.center.counts',
        'unread.counts',
        'timeline.mention_candidates',
        'timeline.index.rows', 'timeline.member.rows', 'timeline.tag.rows',
        'group.talk.mention_candidates', 'group.talk.rows',
        'message.chat.recipients',
        'message.chat.withdrawn.messages',
        'member.config.passkeys.options',
        'member.reauth.passkey.options',
    ];

    /**
     * Parameterless OpenPNE 3 confirm pages: Classic renders a confirm Blade, Modern confirms inline,
     * so under modern_only a direct GET redirects to the community. Their parameterized siblings
     * (delete/unlink/purge confirms) are asserted case-by-case below, like the show pages.
     */
    private const REDIRECTS_UNDER_MODERN = [
        // Not confirms: OpenPNE 3 URLs whose Modern home is another canonical page.
        'friend.manage',
        'group.join.show',
        'group.quit.show',
        'group.members.appoint.show',
        'group.members.demote.show',
        'group.members.drop.show',
        'group.members.transfer.show',
        // The mailbox's reading pages: Modern reads the same store as chat, so each lands in the
        // conversation list or in one conversation.
        'message.index',
        'message.index_compat',
        'message.receive',
        'message.send',
        'message.draft',
        'message.trash',
        'message.compose',
    ];

    /** Canonical GET route names asserted to render Inertia above (the two data-driven tests). */
    private const COVERED = [
        'home', 'dashboard', 'home.issues', 'home.latest',
        'diary.list', 'diary.list_friend', 'diary.search', 'diary.new', 'diary.comment.history',
        'timeline.index', 'timeline.new',
        'friend.list', 'friend.requests', 'friend.link.show',
        'block.list', 'block.add.show',
        'member.search', 'member.config', 'member.profile.edit', 'member.avatar.edit',
        'member.config.email.edit', 'member.config.password.edit', 'member.config.withdrawal.edit',
        'member.config.mfa.edit', 'member.config.recovery-codes.edit', 'member.config.passkeys.edit', 'member.config.notifications.edit', 'member.config.ai',
        'group.search', 'group.list_mine', 'group.edit', 'group.members', 'group.members.pending',
        'group.recent', 'group.topics.recent', 'group.events.recent',
        'message.chat.index', 'message.chat.new', 'message.chat.withdrawn',
        'member.invite',
        'notifications.index',
        'member.admin_entry',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('openpne.surface_mode', 'modern_only');
    }

    #[DataProvider('memberPages')]
    public function test_member_page_renders_modern_under_modern_only(string $uri): void
    {
        $member = Member::factory()->create();

        $this->followingRedirects()->actingAs($member)->get($uri)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page);
    }

    /** @return array<string, array{string}> */
    public static function memberPages(): array
    {
        return [
            'home' => ['/'],
            'dashboard' => ['/dashboard'],
            'back issues' => ['/home/issues'],
            'latest issue' => ['/home/latest'],
            'diary list' => ['/diary/list'],
            'diary friend list' => ['/diary/listFriend'],
            'diary search' => ['/diary/search'],
            'diary new' => ['/diary/new'],
            'diary comment history' => ['/diary/comment/history'],
            'timeline' => ['/timeline'],
            'timeline new' => ['/timeline/new'],
            'friend list' => ['/friend/list'],
            'friend manage (redirects to the list)' => ['/friend/manage'],
            'friend requests' => ['/friend/requests'],
            'block list' => ['/block/list'],
            'member search' => ['/member/search'],
            'member config' => ['/member/config'],
            'member profile edit' => ['/member/edit/profile'],
            'member avatar' => ['/member/avatar'],
            'ai accounts' => ['/member/config/ai'],
            'passkeys' => ['/member/config/passkeys'],
            'recovery codes' => ['/member/config/recovery-codes'],
            'community search' => ['/groups'],
            'community joined' => ['/groups/mine'],
            'community recent activity' => ['/groups/recent'],
            'recent topics' => ['/topics'],
            'recent events' => ['/events'],
            'notification feed' => ['/notifications'],
            'community create form' => ['/groups/edit'],
            'invite' => ['/invite'],
            'conversation list' => ['/messages'],
            'new message picker' => ['/messages/new'],
            // The mailbox boxes: each redirects into the conversation list, which is what renders.
            'message index' => ['/message'],
            'message index alias' => ['/message/index'],
            'message inbox' => ['/message/receiveList'],
            'message sent' => ['/message/sendList'],
            'message drafts' => ['/message/draftList'],
            'message trash' => ['/message/dustList'],
            'withdrawn conversation' => ['/messages/withdrawn'],
        ];
    }

    /** Parameterised by ?id=, so outside the classification guard's enumeration. */
    public function test_member_target_pages_render_modern_under_modern_only(): void
    {
        [$viewer, $target] = Member::factory()->count(2)->create();

        $uris = [
            "/friend/link?id={$target->getKey()}",
            "/block/add?id={$target->getKey()}",
        ];
        foreach ($uris as $uri) {
            $this->actingAs($viewer)->get($uri)
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page);
        }
    }

    /** Parameterised and admin-only, so outside the classification guard's enumeration. */
    public function test_community_management_pages_render_modern_under_modern_only(): void
    {
        $admin = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $admin->getKey()]);

        foreach ([
            "/groups/{$group->getKey()}/members",
            "/groups/{$group->getKey()}/members/pending",
            "/groups/{$group->getKey()}/members/manage",
        ] as $uri) {
            $this->actingAs($admin)->get($uri)
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page);
        }
    }

    public function test_the_admin_entry_renders_modern_under_modern_only(): void
    {
        $this->actingAs(Member::factory()->administrator()->create())->get('/member/admin-entry')
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('auth/admin-entry'));
    }

    /** The classification guard covers only parameterless routes, so the parameterized show pages are asserted explicitly. */
    public function test_parameterized_member_show_pages_render_modern_under_modern_only(): void
    {
        $viewer = Member::factory()->create();
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $group = Group::factory()->create();

        $this->actingAs($viewer)->get('/timeline/tag/op4')
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('timeline/tag'));

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('member/show'));
        $this->actingAs($viewer)->get("/diary/{$diary->getKey()}")
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('diary/show'));
        $this->actingAs($viewer)->get("/groups/{$group->getKey()}")
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('group/show'));

        $aiAccount = Member::factory()->aiAccount($viewer)->create();
        $this->actingAs($viewer)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('member/config/ai/show'));
    }

    /** A renamed or removed page left in a list, or a typo, would otherwise pass the classification test silently. */
    public function test_allowlisted_names_are_registered_routes(): void
    {
        foreach ([...self::KNOWN_LEAKS, ...self::REDIRECTS_UNDER_MODERN, ...self::FRAGMENTS] as $name) {
            $this->assertTrue(Route::has($name), "Allowlisted route [{$name}] no longer exists — remove it or fix the name.");
        }
    }

    /**
     * Every parameterless member-facing canonical GET must be in one list, so a new Classic-only page
     * fails here until it is Modernized or consciously allowlisted; parameterized routes are asserted
     * case-by-case instead.
     */
    public function test_every_parameterless_member_canonical_get_is_classified(): void
    {
        $unclassified = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            $uri = $route->uri();

            if ($name === null) {
                continue;
            }
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            if (str_contains($uri, '{') || str_starts_with($uri, 'admin')) {
                continue;
            }
            // Member-guarded only.
            $mw = $route->gatherMiddleware();
            $memberGuarded = (bool) array_filter($mw, fn ($m) => $m === 'auth' || str_contains((string) $m, 'Authenticate'));
            if (! $memberGuarded) {
                continue;
            }
            // Out of scope: Fortify/guest auth (separate modern_only concern) and Closure compat
            // redirects (aliases that only redirect, not surface-rendering pages).
            if (str_starts_with($name, 'password.') || in_array($name, ['login', 'register', 'register.sent', 'register.form', 'logout', 'passport.authorizations.authorize'], true)) {
                continue;
            }
            if ($route->getActionName() === 'Closure') {
                continue;
            }
            if (in_array($name, self::COVERED, true) || in_array($name, self::KNOWN_LEAKS, true)
                || in_array($name, self::REDIRECTS_UNDER_MODERN, true) || in_array($name, self::FRAGMENTS, true)) {
                continue;
            }

            $unclassified[] = "{$name} ({$uri})";
        }

        $this->assertSame([], $unclassified, 'Unclassified parameterless modern_only pages (add to COVERED once Modernized, to REDIRECTS_UNDER_MODERN for a confirm page, to FRAGMENTS if it is not a page, or to KNOWN_LEAKS): '.implode(', ', $unclassified));
    }

    /** Asserts the valid-token render, since a Classic render could hide behind the invalid-token redirect. */
    public function test_valid_token_email_change_confirm_renders_modern_under_modern_only(): void
    {
        $member = Member::factory()->create();
        $token = str_repeat('a', 40);
        EmailChangeRequest::create([
            'member_id' => $member->getKey(),
            'new_email' => 'new@example.com',
            'token' => hash('sha256', $token),
            'created_at' => now(),
        ]);

        $this->actingAs($member)->get("/member/config/email/confirm/{$token}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/email-change-confirm')
                ->where('newEmail', 'new@example.com'));
    }

    /**
     * The cancel token landing is guest-reachable (the token proves control of the old address), so
     * it is asserted without a login — its own test, since actingAs in a shared test would persist.
     */
    public function test_email_change_cancel_renders_modern_for_a_guest_under_modern_only(): void
    {
        $member = Member::factory()->create();
        $cancelToken = str_repeat('b', 40);
        EmailChangeRequest::create([
            'member_id' => $member->getKey(),
            'new_email' => 'new@example.com',
            'token' => hash('sha256', str_repeat('a', 40)),
            'cancel_token' => hash('sha256', $cancelToken),
            'created_at' => now(),
        ]);

        $this->get("/member/config/email/cancel/{$cancelToken}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/email-change-cancel')
                ->where('newEmail', 'new@example.com'));
    }

    /** Asserts the valid-token render with a live factor (so it does not redirect out), since a Classic render could hide behind the invalid-token redirect. */
    public function test_valid_token_mfa_reset_renders_modern_under_modern_only(): void
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        $token = str_repeat('c', 40);
        MfaResetRequest::create([
            'member_id' => $member->getKey(),
            'token' => hash('sha256', $token),
            'created_at' => now(),
        ]);

        $this->get("/member/mfa/reset/{$token}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/mfa-reset')
                ->where('token', $token));
    }

    /**
     * The parameterless confirm pages: redirect under modern_only (Modern confirms inline), still a
     * Classic confirm page under a coexistence mode.
     */
    public function test_join_and_quit_confirms_redirect_under_modern_only_and_render_under_classic(): void
    {
        $member = Member::factory()->create();
        $toJoin = Group::factory()->create();
        $toQuit = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $toQuit->getKey(), 'member_id' => $member->getKey()]);

        $this->actingAs($member)->get("/groups/{$toJoin->getKey()}/join")
            ->assertRedirect(route('group.show', $toJoin));
        $this->actingAs($member)->get("/groups/{$toQuit->getKey()}/quit")
            ->assertRedirect(route('group.show', $toQuit));

        config()->set('openpne.surface_mode', 'classic_default');

        $this->actingAs($member)->get("/groups/{$toJoin->getKey()}/join")
            ->assertOk()->assertSee('id="page_community_join"', false);
        $this->actingAs($member)->get("/groups/{$toQuit->getKey()}/quit")
            ->assertOk()->assertSee('id="page_community_quit"', false);
    }

    /**
     * The parameterized OpenPNE 3 confirm pages (delete/unlink/purge): under modern_only each
     * redirects to its context page — the screen whose inline dialog replaces the confirm.
     */
    public function test_parameterized_confirm_pages_redirect_under_modern_only(): void
    {
        $viewer = Member::factory()->create();

        $diary = Diary::factory()->create(['member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('diary.delete.show', $diary))
            ->assertRedirect(route('diary.show', $diary));

        $comment = DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('diary.comment.delete.show', ['comment' => $comment->getKey()]))
            ->assertRedirect(route('diary.show', $diary));

        $post = TimelinePost::factory()->create(['member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('timeline.delete.show', ['timelinePost' => $post->getKey()]))
            ->assertRedirect(route('timeline.show', ['timelinePost' => $post->getKey()]));

        $group = Group::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('group.delete.show', $group))
            ->assertRedirect(route('group.show', $group));

        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('group.topics.delete.show', $topic))
            ->assertRedirect(route('group.topics.show', $topic));

        $topicComment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('group.topics.comment.delete.show', ['comment' => $topicComment->getKey()]))
            ->assertRedirect(route('group.topics.show', $topic));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $message = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('group.talk.delete.show', ['group' => $group, 'message' => $message]))
            ->assertRedirect(route('group.talk.show', ['group' => $group, 'm' => $message->getKey()]));

        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('group.events.delete.show', $event))
            ->assertRedirect(route('group.events.show', $event));

        $eventComment = GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $viewer->getKey()]);
        $this->actingAs($viewer)->get(route('group.events.comment.delete.show', ['comment' => $eventComment->getKey()]))
            ->assertRedirect(route('group.events.show', $event));

        $friend = Member::factory()->create();
        DB::table('friendships')->insert([
            ['member_id' => $viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $viewer->getKey(), 'created_at' => now()],
        ]);
        $this->actingAs($viewer)->get(route('friend.unlink.show', ['member' => $friend->getKey()]))
            ->assertRedirect(route('member.profile.show', ['member' => $friend->getKey()]));

        $message = DirectMessage::factory()->create(['sender_id' => $friend->getKey()]);
        DirectMessageRecipient::factory()->create([
            'direct_message_id' => $message->getKey(),
            'recipient_id' => $viewer->getKey(),
            'recipient_deleted_at' => now(),
        ]);
        // Modern has no trash screen, so the purge confirm lands in the conversation.
        $this->actingAs($viewer)->get(route('message.trash.purge.confirm', ['message' => $message->getKey()]))
            ->assertRedirect(route('message.chat.show', ['member' => $friend->getKey()]));
    }
}
