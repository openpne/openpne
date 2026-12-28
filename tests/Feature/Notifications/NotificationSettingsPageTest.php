<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Http\Requests\Member\UpdateNotificationSettingsRequest;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\Friend\FriendRequestAcceptedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use App\Support\PushDelivery;
use App\Support\SnsSettingKey;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

class NotificationSettingsPageTest extends TestCase
{
    use FakesWebPushTransport;
    use RefreshDatabase;

    public function test_modern_page_lists_only_wired_kinds_grouped_by_category(): void
    {
        $member = Member::factory()->create();
        $member->setNotificationSetting(NotificationKind::DirectMessageNew, NotificationChannel::Mail, false);

        $this->actingAs($member)->get('/member/config/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/config/notifications')
                ->has('form.groups', 9)
                ->where('form.groups.0.key', 'timeline')
                ->where('form.groups.0.caption', __('%Activity%'))
                // Five, not six: timeline_new_post_community went dormant at the group-talk cutover.
                ->has('form.groups.0.kinds', 5)
                ->where('form.groups.0.kinds.0.kind', 'timeline_new_post')
                ->where('form.groups.0.kinds.1.dependOnNot', 'timeline_new_post')
                ->where('form.groups.0.kinds.2.kind', 'timeline_reply_post')
                ->where('form.groups.0.kinds.3.kind', 'timeline_related_post')
                ->where('form.groups.0.kinds.4.kind', 'timeline_mention')
                ->where('form.groups.0.kinds.4.caption', __('When you are mentioned in a %activity% post'))
                ->where('form.groups.1.key', 'diary')
                ->has('form.groups.1.kinds', 4)
                ->where('form.groups.1.kinds.0.kind', 'diary_new_post')
                ->where('form.groups.1.kinds.1.dependOnNot', 'diary_new_post')
                ->where('form.groups.2.key', 'group_topic')
                ->has('form.groups.2.kinds', 4)
                ->where('form.groups.2.kinds.0.kind', 'group_topic_new_post')
                ->where('form.groups.2.kinds.1.kind', 'group_topic_comment_new_post')
                ->where('form.groups.3.key', 'group_event')
                ->has('form.groups.3.kinds', 7)
                ->where('form.groups.3.kinds.0.kind', 'group_event_new_post')
                ->where('form.groups.3.kinds.4.kind', 'group_event_arrangements_changed')
                ->where('form.groups.4.key', 'group_talk')
                ->has('form.groups.4.kinds', 3)
                ->where('form.groups.4.kinds.0.kind', 'group_talk_mention')
                ->where('form.groups.4.kinds.0.caption', __('When you are mentioned in a %community% talk message (except in a %community% whose talk notifications you set to none)'))
                ->where('form.groups.4.kinds.1.kind', 'group_talk_reply')
                ->where('form.groups.4.kinds.1.web', true)
                ->where('form.groups.4.kinds.1.mail', false)
                // Its web toggle reads the site default, which an OSS install leaves at mentions-only.
                ->where('form.groups.4.kinds.2.kind', 'group_talk_new_message')
                ->where('form.groups.4.kinds.2.web', false)
                ->where('form.groups.4.kinds.2.mail', false)
                ->where('form.groups.5.key', 'group_todo')
                ->where('form.groups.5.kinds.0.channels', ['web'])
                ->where('form.groups.6.key', 'friend_link')
                ->has('form.groups.6.kinds', 2)
                ->where('form.groups.6.kinds.0.kind', 'friend_link_confirm')
                ->where('form.groups.6.kinds.0.web', true)
                ->where('form.groups.7.key', 'direct_message')
                ->where('form.groups.7.kinds.0.mail', false)
                ->where('form.groups.7.kinds.1.dependOnNot', 'direct_message_new')
                ->where('form.groups.8.key', 'reactions')
                ->where('form.groups.8.kinds.0.kind', 'reaction_received')
                ->where('form.groups.8.kinds.0.channels', ['web']),
            );
    }

    public function test_the_site_default_flag_marks_an_inherited_value_until_the_member_overrides_it(): void
    {
        $member = Member::factory()->create();
        $member->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web, true);

        $this->actingAs($member)->get('/member/config/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                // All four are false: the overridden web channel is the member's own, mail's default is
                // fixed off, and a kind with no site default is never labelled, row or no row.
                ->where('form.groups.4.kinds.2.kind', 'group_talk_new_message')
                ->where('form.groups.4.kinds.2.siteDefault.web', false)
                ->where('form.groups.4.kinds.2.siteDefault.mail', false)
                ->where('form.groups.4.kinds.0.kind', 'group_talk_mention')
                ->where('form.groups.4.kinds.0.siteDefault.web', false)
                ->where('form.groups.4.kinds.0.siteDefault.mail', false),
            );
    }

    public function test_the_modern_page_lists_the_rooms_with_a_choice_of_their_own(): void
    {
        $member = Member::factory()->create();
        $muted = Group::factory()->create(['name' => 'Anvil']);
        GroupMember::factory()->create(['group_id' => $muted->getKey(), 'member_id' => $member->getKey(), 'talk_notify_level' => 'mentions']);
        $audible = Group::factory()->create(['name' => 'Bellows']);
        GroupMember::factory()->create(['group_id' => $audible->getKey(), 'member_id' => $member->getKey()]);

        $this->actingAs($member)->get('/member/config/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('talkRooms', 1)
                ->where('talkRooms.0.id', $muted->getKey())
                ->where('talkRooms.0.name', 'Anvil')
                ->where('talkRooms.0.level', 'mentions'),
            );
    }

    public function test_the_modern_page_carries_push_props_when_the_site_is_configured(): void
    {
        $this->configureVapid();

        $this->actingAs(Member::factory()->create())->get('/member/config/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/config/notifications')
                ->where('push.vapidPublicKey', config('webpush.vapid.public_key'))
                ->where('pushSettings.enabled', true)
                ->has('form.groups', 9)
                ->where('form.groups.0.kinds.0.kind', 'timeline_new_post'),
            );
    }

    public function test_the_push_shared_prop_is_absent_without_a_vapid_keypair(): void
    {
        config(['webpush.vapid.public_key' => '', 'webpush.vapid.private_key' => '']);

        $this->actingAs(Member::factory()->create())->get('/member/config/notifications')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('push', null)
                // The controller still ships the pause-switch value; the UI hides on the null shared prop.
                ->where('pushSettings.enabled', true)
                ->has('form.groups', 9),
            );
    }

    public function test_modern_single_toggle_saves_and_returns_to_the_detail_page(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();

        $this->actingAs($member)
            ->post('/member/config/notifications', ['settings' => ['friend_link_confirm' => ['mail' => false]]])
            ->assertRedirect(route('member.config.notifications.edit'));

        $this->assertFalse($member->fresh()->wantsNotification(NotificationKind::FriendLinkConfirm, NotificationChannel::Mail));
        // The other channel is untouched (partial map semantics).
        $this->assertTrue($member->fresh()->wantsNotification(NotificationKind::FriendLinkConfirm, NotificationChannel::Web));
    }

    public function test_classic_bulk_save_persists_and_returns_to_the_category_page(): void
    {
        $member = Member::factory()->create();

        // The Classic form posts every rendered control ('0' via the hidden input when unchecked).
        $this->actingAs($member)->post('/member/config/notifications', ['settings' => [
            'friend_link_confirm' => ['web' => '1', 'mail' => '0'],
            'friend_link_complete' => ['web' => '1', 'mail' => '1'],
            'direct_message_new' => ['web' => '0', 'mail' => '0'],
            'direct_message_new_only_friends' => ['web' => '1', 'mail' => '1'],
        ]])
            ->assertRedirect(route('member.config', ['category' => 'notification']))
            ->assertSessionHas('status');

        $fresh = $member->fresh();
        $this->assertFalse($fresh->wantsNotification(NotificationKind::FriendLinkConfirm, NotificationChannel::Mail));
        $this->assertTrue($fresh->wantsNotification(NotificationKind::FriendLinkComplete, NotificationChannel::Mail));
        $this->assertFalse($fresh->wantsNotification(NotificationKind::DirectMessageNew, NotificationChannel::Web));
        $this->assertTrue($fresh->wantsNotification(NotificationKind::DirectMessageNewOnlyFriends, NotificationChannel::Web));
    }

    public function test_only_wired_kinds_are_writable(): void
    {
        // Pinned against the registry rather than against one dormant kind, so an unwired kind added
        // later cannot become writable by the allowlist drifting from wiredCases().
        $this->assertSame(
            array_map(fn (NotificationKind $kind): string => $kind->value, NotificationKind::wiredCases()),
            $this->writableKinds(),
        );

        $member = Member::factory()->create();

        $this->actingAs($member)
            ->from('/member/config/notifications')
            ->post('/member/config/notifications', ['settings' => ['not_a_kind' => ['mail' => false]]])
            ->assertSessionHasErrors('settings');

        $this->assertDatabaseCount('member_notification_settings', 0);
    }

    /** @return list<string> the kinds the form request's `array:` allowlist accepts */
    private function writableKinds(): array
    {
        $rules = (new UpdateNotificationSettingsRequest)->rules()['settings'];
        $allowlist = collect($rules)->first(fn (string $rule): bool => str_starts_with($rule, 'array:'));

        return explode(',', substr((string) $allowlist, strlen('array:')));
    }

    public function test_an_unknown_channel_is_rejected(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)
            ->from('/member/config/notifications')
            ->post('/member/config/notifications', ['settings' => ['direct_message_new' => ['push' => true]]])
            ->assertSessionHasErrors('settings.direct_message_new');

        $this->assertDatabaseCount('member_notification_settings', 0);
    }

    public function test_classic_category_page_renders_the_form(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/member/config?category=notification')
            ->assertOk()
            ->assertSee('id="member_config_notification"', false)
            ->assertSee('action="'.route('member.config.notifications').'"', false)
            ->assertSee(NotificationKind::FriendLinkConfirm->caption())
            ->assertSee(NotificationKind::DirectMessageNew->caption())
            ->assertSee(NotificationKind::TimelineNewPost->caption())
            ->assertSee(NotificationKind::GroupTalkMention->caption())
            // Dormant since the group-talk cutover: registered, but off the page.
            ->assertDontSee(NotificationKind::TimelineNewPostCommunity->caption());
    }

    public function test_classic_page_says_in_app_also_gates_push_only_to_a_member_with_a_device(): void
    {
        $note = 'Turning off In-app notifications for a kind also stops its push notifications to your devices.';
        $this->configureVapid();
        $subscribed = Member::factory()->create();
        $subscribed->updatePushSubscription('https://push.example.com/a', str_repeat('k', 87), str_repeat('a', 22), 'aes128gcm');

        $this->actingAs($subscribed)->get('/member/config?category=notification')->assertOk()->assertSee($note);
        $this->actingAs(Member::factory()->create())->get('/member/config?category=notification')->assertOk()->assertDontSee($note);

        $subscribed->setPushDelivery(PushDelivery::Disabled);
        $this->actingAs($subscribed)->get('/member/config?category=notification')->assertOk()->assertDontSee($note);
        $subscribed->setPushDelivery(PushDelivery::Enabled);

        config(['webpush.vapid.public_key' => '', 'webpush.vapid.private_key' => '']);
        $this->actingAs($subscribed)->get('/member/config?category=notification')->assertOk()->assertDontSee($note);
    }

    public function test_with_friends_off_neither_surface_offers_a_friends_only_variant(): void
    {
        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/member/config/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.groups', fn ($groups): bool => collect($groups)->flatMap(fn (array $group): array => $group['kinds'])
                    ->every(fn (array $kind): bool => $kind['dependOnNot'] === null))
                ->where('form.groups.0.kinds.0.kind', 'timeline_new_post')
                ->where('form.groups.1.kinds.0.kind', 'diary_new_post')
                ->where('form.groups.6.kinds.0.kind', 'direct_message_new'),
            );

        $classic = $this->actingAs($member)->get('/member/config?category=notification')
            ->assertSee(NotificationKind::DiaryNewPost->caption());
        foreach ([NotificationKind::TimelineNewPostOnlyFriends, NotificationKind::DiaryNewPostOnlyFriends, NotificationKind::DirectMessageNewOnlyFriends] as $kind) {
            $classic->assertDontSee($kind->caption());
        }
    }

    public function test_turning_a_kind_off_while_friends_are_off_turns_its_hidden_variant_off_too(): void
    {
        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/notifications', ['settings' => ['diary_new_post' => ['mail' => false]]]);

        $fresh = $member->fresh();
        $this->assertFalse($fresh->wantsNotification(NotificationKind::DiaryNewPostOnlyFriends, NotificationChannel::Mail));
        $this->assertTrue($fresh->wantsNotification(NotificationKind::DiaryNewPostOnlyFriends, NotificationChannel::Web));
    }

    public function test_re_posting_an_unchanged_off_keeps_a_stored_friends_only_choice(): void
    {
        $member = Member::factory()->create();
        $member->setNotificationSetting(NotificationKind::DiaryNewPost, NotificationChannel::Mail, false);
        $this->setSnsSetting(Feature::Friend->settingKey(), false);

        // The Classic form posts every rendered control, the broad kind included, on any save.
        $this->actingAs($member)->post('/member/config/notifications', ['settings' => ['diary_new_post' => ['mail' => '0', 'web' => '1']]]);

        $this->assertTrue($member->fresh()->wantsNotification(NotificationKind::DiaryNewPostOnlyFriends, NotificationChannel::Mail));
    }

    #[DataProvider('newPostMailChoices')]
    public function test_a_choice_about_new_post_mail_outlives_the_site_default(bool $default, bool $all, bool $friends): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryNewPostMailDefault, $default);
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/notifications', ['settings' => [
            'diary_new_post' => ['mail' => $all],
            'diary_new_post_only_friends' => ['mail' => $friends],
        ]]);
        $this->setSnsSetting(SnsSettingKey::DiaryNewPostMailDefault, ! $default);

        $fresh = $member->fresh();
        $this->assertSame([$all, $friends], [
            $fresh->wantsNotification(NotificationKind::DiaryNewPost, NotificationChannel::Mail),
            $fresh->wantsNotification(NotificationKind::DiaryNewPostOnlyFriends, NotificationChannel::Mail),
        ]);
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function newPostMailChoices(): iterable
    {
        yield 'on by default, friends only' => [true, false, true];
        yield 'on by default, off' => [true, false, false];
        yield 'off by default, friends only' => [false, false, true];
        yield 'off by default, all' => [false, true, true];
    }

    public function test_a_save_that_leaves_new_post_mail_alone_neither_makes_nor_drops_a_choice(): void
    {
        $chose = Member::factory()->create();
        $chose->notificationSettings()->createMany([
            ['kind' => 'timeline_new_post', 'channel' => 'mail', 'is_enabled' => true],
            ['kind' => 'timeline_new_post_only_friends', 'channel' => 'mail', 'is_enabled' => true],
        ]);
        $never = Member::factory()->create();

        foreach ([$chose, $never] as $member) {
            $this->actingAs($member)->post('/member/config/notifications', ['settings' => [
                'timeline_new_post' => ['web' => '0', 'mail' => '1'],
                'timeline_new_post_only_friends' => ['web' => '1', 'mail' => '1'],
            ]]);
        }
        $this->setSnsSetting(SnsSettingKey::TimelineNewPostMailDefault, false);

        $this->assertTrue($chose->fresh()->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Mail));
        $this->assertFalse($never->fresh()->wantsNotification(NotificationKind::TimelineNewPost, NotificationChannel::Mail));
    }

    public function test_classic_category_page_explains_the_talk_settings_reach_and_lists_the_rooms_with_their_own(): void
    {
        $member = Member::factory()->create();
        $muted = Group::factory()->create(['name' => 'Anvil']);
        GroupMember::factory()->create(['group_id' => $muted->getKey(), 'member_id' => $member->getKey(), 'talk_notify_level' => 'mentions']);
        $audible = Group::factory()->create(['name' => 'Bellows']);
        GroupMember::factory()->create(['group_id' => $audible->getKey(), 'member_id' => $member->getKey()]);

        $this->actingAs($member)->get('/member/config?category=notification')
            ->assertOk()
            ->assertSee(__('Applies to every %community% you belong to. The bell at the top of a %community%\'s talk is for that %community% alone.'))
            ->assertSee(__('%Communities% with their own setting'))
            ->assertSee('Anvil</a> ('.__('Only mentions and replies').')', false)
            ->assertSee(route('group.talk.show', ['group' => $muted->getKey()]), false)
            ->assertDontSee('Bellows');
    }

    public function test_legacy_config_notification_url_redirects_to_the_category(): void
    {
        $this->get('/member/configNotification')
            ->assertRedirect(route('member.config', ['category' => 'notification']));
    }

    public function test_the_link_in_a_notification_mail_opens_the_settings_of_the_members_surface(): void
    {
        $mail = (new FriendRequestAcceptedNotification(Member::factory()->create()))->locale('en')->toMail(Member::factory()->create());
        $this->assertStringContainsString("Change or turn off these mails:\n".url('/member/config?category=notification'), $mail->viewData['body']);

        $member = Member::factory()->create();
        config(['openpne.surface_mode' => 'classic_only']);
        $this->actingAs($member)->get('/member/config?category=notification')->assertOk()->assertViewIs('member.config');

        config(['openpne.surface_mode' => 'modern_default']);
        $this->actingAs($member)->get('/member/config?category=notification')->assertRedirect('/member/config/notifications');

        // After Modern's login page, the visit that follows is an Inertia one.
        $visit = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()];
        $this->actingAs($member)->get('/member/config?category=notification', $visit)->assertRedirect('/member/config/notifications');
        $member->setPreferredSurface(Surface::Classic);
        $this->actingAs($member)->get('/member/config?category=notification', $visit)
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', url('/member/config?category=notification'));
        $this->actingAs($member)->get('/member/config?category=notification')->assertOk()->assertViewIs('member.config');
    }
}
