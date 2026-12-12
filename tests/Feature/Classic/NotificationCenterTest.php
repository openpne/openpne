<?php

declare(strict_types=1);

namespace Tests\Feature\Classic;

use App\Features\Notifications\NotificationCenterCategory;
use App\Features\Notifications\NotificationCenterWindow;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Notifications\Diary\DiaryCommentedNotification;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_default');
    }

    public function test_the_sprite_is_one_trigger_that_falls_back_to_the_feed(): void
    {
        $response = $this->actingAs(Member::factory()->create())->get('/')->assertOk();

        // The trigger is a real link, so the control works before the script does — and there is no
        // image map: OpenPNE 3's icons were indicators, never three separate destinations.
        $response->assertSee('id="notificationCenter"', false)
            ->assertSee('href="'.e(route('notifications.index')).'"', false)
            ->assertSee('data-notification-center-url="'.e(route('notifications.center')).'"', false)
            ->assertSee('<img class="ncbutton" src="'.e(asset('images/NOTIFY_CENTER.png')).'" width="92" height="32" alt="">', false)
            ->assertDontSee('usemap', false)
            ->assertDontSee('<area', false);
    }

    public function test_the_panel_and_its_script_ship_with_the_shell(): void
    {
        $this->actingAs(Member::factory()->create())->get('/')
            ->assertOk()
            ->assertSee('id="notificationCenterDetail"', false)
            ->assertSee('id="notificationCenterLoading"', false)
            ->assertSee('id="notificationCenterError"', false)
            ->assertSee(__('There is no new notification.'))
            ->assertSee('aria-expanded="false"', false)
            ->assertSee('aria-controls="notificationCenterDetail"', false)
            // The sprite carries no alt, so the name has to live on the trigger.
            ->assertSee('aria-label="'.e(__('Notification Center')).'"', false)
            ->assertSee(e(asset('js/classic-notification-center.js')), false);
    }

    public function test_the_panel_ends_with_a_link_to_the_feed(): void
    {
        $html = (string) $this->actingAs(Member::factory()->create())->get('/')->assertOk()->getContent();

        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $last = (new \DOMXPath($dom))->query('//div[@id="notificationCenterDetail"]/*[last()]')->item(0);

        $this->assertInstanceOf(\DOMElement::class, $last);
        $this->assertSame('notificationCenterFooter', $last->getAttribute('class'));
        $link = $last->getElementsByTagName('a')->item(0);
        $this->assertSame(route('notifications.index'), $link?->getAttribute('href'));
        $this->assertSame(__('View all notifications'), $link->textContent);
    }

    /** The hole: badges counted off three separate sources would count an unread message under its own badge and under the third one. */
    public function test_the_three_badges_partition_the_panels_rows_without_overlap(): void
    {
        $viewer = Member::factory()->create();
        $actor = Member::factory()->create();
        $this->seedRow($viewer, DirectMessageReceivedNotification::class, ['kind' => 'direct_message_received', 'sender_id' => $actor->getKey()]);
        $this->seedRow($viewer, FriendRequestedNotification::class, ['kind' => 'friend_requested', 'requester_id' => $actor->getKey()]);
        $this->seedRow($viewer, DiaryCommentedNotification::class, ['kind' => 'diary_commented', 'commenter_id' => $actor->getKey()]);

        $content = (string) $this->actingAs($viewer)->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<span id="nc_icon1">1</span>', $content);
        $this->assertStringContainsString('<span id="nc_icon2">1</span>', $content);
        // One, not three: the message and the request belong to the other two badges.
        $this->assertStringContainsString('<span id="nc_icon3">1</span>', $content);
    }

    /** The Modern bell counts every unread row; the badges must not stop at the panel's window. */
    public function test_an_unread_row_older_than_the_panels_window_is_still_badged(): void
    {
        $viewer = Member::factory()->create();
        $actor = Member::factory()->create();
        $this->seedRow($viewer, DirectMessageReceivedNotification::class, ['kind' => 'direct_message_received', 'sender_id' => $actor->getKey()], createdAt: now()->subSecond());
        foreach (range(1, NotificationCenterWindow::LIMIT) as $ignored) {
            $this->seedRow($viewer, DiaryCommentedNotification::class, ['kind' => 'diary_commented'], readAt: now(), createdAt: now());
        }

        $content = (string) $this->actingAs($viewer)->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<span id="nc_icon1">1</span>', $content);
        $this->assertStringNotContainsString('id="nc_icon3"', $content);
        $this->assertSame(['nc_icon1' => 1, 'nc_icon2' => 0, 'nc_icon3' => 0], $this->actingAs($viewer)->getJson(route('notifications.center.counts'))->assertOk()->json('badges'));
    }

    public function test_a_same_second_overflow_evicts_by_id_not_by_chance(): void
    {
        $viewer = Member::factory()->create();
        $actor = Member::factory()->create();
        $moment = now();
        // The lexically smallest id in the tie, so the window has to evict this one and no other.
        $viewer->notifications()->create([
            'id' => '00000000-0000-0000-0000-000000000000',
            'type' => DirectMessageReceivedNotification::class,
            'data' => ['kind' => 'direct_message_received', 'sender_id' => $actor->getKey()],
            'created_at' => $moment,
        ]);
        foreach (range(1, NotificationCenterWindow::LIMIT) as $n) {
            $viewer->notifications()->create([
                'id' => sprintf('ffffffff-0000-0000-0000-%012d', $n),
                'type' => DiaryCommentedNotification::class,
                'data' => ['kind' => 'diary_commented'],
                'created_at' => $moment,
            ]);
        }

        $panel = (string) $this->actingAs($viewer)->get(route('notifications.center'))->assertOk()->getContent();

        $this->assertSame(NotificationCenterWindow::LIMIT, substr_count($panel, 'data-notify-id='));
        $this->assertStringNotContainsString('data-notify-id="00000000-0000-0000-0000-000000000000"', $panel);
    }

    public function test_an_unclassified_row_lands_in_the_third_badge(): void
    {
        $viewer = Member::factory()->create();
        $this->seedRow($viewer, DiaryCommentedNotification::class, ['kind' => 'something_added_later']);

        $this->actingAs($viewer)->get('/')
            ->assertOk()
            ->assertSee('<span id="nc_icon3">1</span>', false);
    }

    public function test_a_badge_is_absent_while_its_count_is_zero(): void
    {
        $this->actingAs(Member::factory()->create())->get('/')
            ->assertOk()
            ->assertSee('id="notificationCenter"', false)
            ->assertDontSee('id="nc_icon1"', false)
            ->assertDontSee('id="nc_icon2"', false)
            ->assertDontSee('id="nc_icon3"', false);
    }

    public function test_a_badge_counts_past_the_window_and_clamps_at_99(): void
    {
        $viewer = Member::factory()->create();
        $actor = Member::factory()->create();
        foreach (range(1, 99) as $ignored) {
            $this->seedRow($viewer, DirectMessageReceivedNotification::class, ['kind' => 'direct_message_received', 'sender_id' => $actor->getKey()]);
        }

        $this->actingAs($viewer)->get('/')->assertOk()->assertSee('<span id="nc_icon1">99</span>', false);

        $this->seedRow($viewer, DirectMessageReceivedNotification::class, ['kind' => 'direct_message_received', 'sender_id' => $actor->getKey()]);
        $this->freshRequestState();

        $this->actingAs($viewer)->get('/')->assertOk()->assertSee('<span id="nc_icon1">99+</span>', false);
    }

    public function test_each_classified_class_writes_a_kind_of_its_own_badge(): void
    {
        [$viewer, $actor] = Member::factory()->count(2)->create();
        $message = DirectMessage::factory()->create(['sender_id' => $actor->getKey()]);

        foreach ([new DirectMessageReceivedNotification($actor, $message), new FriendRequestedNotification($actor)] as $notification) {
            $this->assertSame(
                NotificationCenterCategory::for($notification->toArray($viewer)['kind']),
                NotificationCenterCategory::forType($notification::class),
            );
            $this->assertNotSame(NotificationCenterCategory::Other, NotificationCenterCategory::forType($notification::class));
        }
    }

    public function test_reading_everything_clears_the_badges(): void
    {
        $viewer = Member::factory()->create();
        $this->seedRow($viewer, DirectMessageReceivedNotification::class, ['kind' => 'direct_message_received']);

        $this->actingAs($viewer)->post(route('notifications.readAll'));
        $this->freshRequestState();

        $this->actingAs($viewer)->get('/')->assertOk()->assertDontSee('id="nc_icon1"', false);
    }

    public function test_a_guest_on_a_web_public_page_gets_no_notification_center(): void
    {
        $owner = Member::factory()->create(['profile_visibility' => Visibility::Open]);
        $profile = Profile::factory()->create(['is_public_web' => true]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(), 'profile_id' => $profile->getKey(),
            'value' => 'public-value', 'visibility' => Visibility::Open,
        ]);

        $this->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertSee('id="globalNav"', false)
            ->assertDontSee('id="notificationCenter"', false);
    }

    public function test_a_signed_in_member_keeps_the_notification_center_on_an_error_page(): void
    {
        $viewer = Member::factory()->create();
        $sender = Member::factory()->create();
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey()]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $viewer->getKey()]);
        $this->seedRow($viewer, DirectMessageReceivedNotification::class, ['kind' => 'direct_message_received', 'sender_id' => $sender->getKey()]);

        // The Classic error screen is the site's own shell, so the header it carries is the whole
        // header.
        $this->actingAs($viewer)->get('/diary/999999')
            ->assertNotFound()
            ->assertSee('id="notificationCenter"', false)
            ->assertSee('id="nc_icon1"', false);
    }

    public function test_a_guest_error_page_has_no_notification_center(): void
    {
        $this->get('/diary/999999')
            ->assertRedirect(); // a guest is sent to the login form before the diary is looked up

        $this->get('/no-such-url-at-all')
            ->assertNotFound()
            ->assertDontSee('id="notificationCenter"', false);
    }

    /** @param array<string, mixed> $data */
    private function seedRow(Member $member, string $type, array $data, ?\DateTimeInterface $readAt = null, ?\DateTimeInterface $createdAt = null): void
    {
        $member->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => $type,
            'data' => $data,
            'read_at' => $readAt,
            'created_at' => $createdAt ?? now(),
        ]);
    }
}
