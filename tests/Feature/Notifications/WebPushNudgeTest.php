<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Features\Notifications\NotificationKindLabel;
use App\Jobs\BroadcastDiaryPosted;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\DirectMessageFile;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\Push\WebPushNudge;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\PushDelivery;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

class WebPushNudgeTest extends TestCase
{
    use FakesWebPushTransport;
    use RefreshDatabase;

    private const ENDPOINT = 'https://push.example.com/subscription/abc';

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureVapid();
        $this->fakeWebPushTransport();
    }

    public function test_a_subscribed_member_is_pushed_when_a_feed_row_is_written(): void
    {
        $sender = Member::factory()->create(['name' => 'Kaoru']);
        $recipient = $this->subscribed();

        $this->notifyOfMessage($recipient, $sender, 'See you at 10.');

        $pushes = $this->pushesTo(self::ENDPOINT);
        $this->assertCount(1, $pushes);
        $this->assertSame(__(':name sent you a message.', ['name' => 'Kaoru']), $pushes[0]['title']);
        $this->assertSame('See you at 10.', $pushes[0]['body']);
        $this->assertSame(app_icon_url(192), $pushes[0]['icon']);
        $this->assertSame('openpne-notifications', $pushes[0]['tag']);
        $this->assertSame('/notifications', $pushes[0]['data']['url']);
        $this->assertSame(1, $pushes[0]['data']['unreadCount']);
    }

    public function test_no_push_without_a_vapid_keypair(): void
    {
        config(['webpush.vapid.public_key' => '', 'webpush.vapid.private_key' => '']);
        $recipient = $this->subscribed();

        $this->notifyOfMessage($recipient, Member::factory()->create());

        // The feed row is unaffected — the keys switch push off, not the notification.
        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertSame([], $this->webPushTransport->sent);
    }

    public function test_no_push_while_the_member_has_delivery_paused(): void
    {
        $recipient = $this->subscribed();
        $recipient->setPushDelivery(PushDelivery::Disabled);

        $this->notifyOfMessage($recipient, Member::factory()->create());

        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertSame([], $this->webPushTransport->sent);
    }

    public function test_no_push_to_a_member_with_no_subscribed_device(): void
    {
        $recipient = Member::factory()->create();

        $this->notifyOfMessage($recipient, Member::factory()->create());

        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertSame([], $this->webPushTransport->sent);
    }

    public function test_an_opted_out_kind_writes_no_row_and_so_pushes_nothing(): void
    {
        $recipient = $this->subscribed();
        $recipient->setNotificationSetting(NotificationKind::DirectMessageNew, NotificationChannel::Web, false);

        $this->notifyOfMessage($recipient, Member::factory()->create());

        $this->assertSame(0, $recipient->notifications()->count());
        $this->assertSame([], $this->webPushTransport->sent);
    }

    public function test_the_body_is_written_in_the_members_own_locale(): void
    {
        $sender = Member::factory()->create(['name' => 'Kaoru']);
        $japanese = $this->subscribed('https://push.example.com/ja');
        $japanese->forceFill(['locale' => 'ja'])->save();
        $english = $this->subscribed('https://push.example.com/en');
        $english->forceFill(['locale' => 'en'])->save();

        $this->notifyOfMessage($japanese, $sender);
        $this->notifyOfMessage($english, $sender);

        $this->assertSame('Kaoruさんからメッセージが届きました。', $this->pushesTo('https://push.example.com/ja')[0]['title']);
        $this->assertSame('Kaoru sent you a message.', $this->pushesTo('https://push.example.com/en')[0]['title']);
    }

    /** Sent directly here: the interleave has no request shape. */
    public function test_an_actor_who_withdrew_before_the_send_degrades_to_the_fallback_label(): void
    {
        $recipient = $this->subscribed();
        $goneActorId = Member::factory()->create()->getKey();
        Member::destroy($goneActorId);

        $recipient->notify(new WebPushNudge(['kind' => 'direct_message_received'], (int) $goneActorId));

        $this->assertSame(
            __(':name sent you a message.', ['name' => __('%Withdrawn_member%')]),
            $this->pushesTo(self::ENDPOINT)[0]['title'],
        );
    }

    public function test_a_message_deleted_before_the_send_leaves_the_sentence_without_a_body(): void
    {
        $recipient = $this->subscribed();
        $sender = Member::factory()->create();
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey(), 'body' => 'Gone soon']);
        $message->recipients()->create(['recipient_id' => $recipient->getKey()]);
        $data = ['kind' => 'direct_message_received', 'sender_id' => $sender->getKey(), 'direct_message_id' => $message->getKey()];
        $message->delete();

        $recipient->notify(new WebPushNudge($data, (int) $sender->getKey()));

        $push = $this->pushesTo(self::ENDPOINT)[0];
        $this->assertSame(__(':name sent you a message.', ['name' => $sender->name]), $push['title']);
        $this->assertArrayNotHasKey('body', $push);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_block_made_before_the_send_stops_it(bool $byTheRecipient): void
    {
        $author = Member::factory()->create();
        $recipient = $this->subscribed();
        [$blocker, $blocked] = $byTheRecipient ? [$recipient, $author] : [$author, $recipient];
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);

        $recipient->notify(new WebPushNudge(['kind' => 'group_talk_new_message'], (int) $author->getKey()));

        $this->assertSame([], $this->webPushTransport->sent);
    }

    /** Their feed rows are written across a block too. */
    #[TestWith([EventArrangementsChangedNotification::KIND])]
    #[TestWith(['group_admin_transfer_requested'])]
    #[TestWith(['group_sub_admin_appointed'])]
    public function test_a_kind_told_across_a_block_is_still_pushed(string $kind): void
    {
        $actor = Member::factory()->create();
        $recipient = $this->subscribed();
        DB::table('member_blocks')->insert(['blocker_id' => $recipient->getKey(), 'blocked_id' => $actor->getKey(), 'created_at' => now()]);

        $recipient->notify(new WebPushNudge(['kind' => $kind], (int) $actor->getKey()));

        $this->assertCount(1, $this->webPushTransport->sent);
    }

    public function test_a_member_banned_before_the_send_is_not_pushed(): void
    {
        $recipient = $this->subscribed();
        $recipient->forceFill(['is_login_rejected' => true])->save();

        $recipient->notify(new WebPushNudge(['kind' => 'direct_message_received'], (int) Member::factory()->create()->getKey()));

        $this->assertSame([], $this->webPushTransport->sent);
    }

    #[TestWith(['https://127.1/s'])]
    #[TestWith(['https://Push.Example.com/s'])]
    #[TestWith(['https://push.example.com:443/s'])]
    public function test_a_device_stored_under_an_earlier_rule_is_passed_over(string $stored): void
    {
        $recipient = $this->subscribed();
        $recipient->updatePushSubscription($stored, str_repeat('k', 87), str_repeat('a', 22), 'aes128gcm');

        $this->notifyOfMessage($recipient, Member::factory()->create());

        $this->assertSame([self::ENDPOINT], array_column($this->webPushTransport->sent, 'endpoint'));
    }

    public function test_a_message_of_pictures_only_previews_as_the_image_stand_in(): void
    {
        $recipient = $this->subscribed();
        $sender = Member::factory()->create();
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey(), 'subject' => null, 'body' => '']);
        $message->recipients()->create(['recipient_id' => $recipient->getKey()]);
        DirectMessageFile::factory()->create(['direct_message_id' => $message->getKey()]);

        $recipient->notify(new DirectMessageReceivedNotification($sender, $message));

        $this->assertSame(__('Image'), $this->pushesTo(self::ENDPOINT)[0]['body']);
    }

    public function test_a_message_reading_zero_is_still_quoted(): void
    {
        $recipient = $this->subscribed();

        $this->notifyOfMessage($recipient, Member::factory()->create(), '0');

        $this->assertSame('0', $this->pushesTo(self::ENDPOINT)[0]['body']);
    }

    public function test_a_legacy_subject_only_message_is_quoted_by_its_subject(): void
    {
        $recipient = $this->subscribed();
        $sender = Member::factory()->create();
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey(), 'subject' => 'Only a subject', 'body' => '']);
        $message->recipients()->create(['recipient_id' => $recipient->getKey()]);

        $recipient->notify(new DirectMessageReceivedNotification($sender, $message));

        $this->assertSame('Only a subject', $this->pushesTo(self::ENDPOINT)[0]['body']);
    }

    /**
     * The push library refuses a payload over 4078 bytes for every device of the recipient at once, and
     * pads only up to 2820; the bound is checked at the widest the inputs can be, in JSON-escaped
     * Japanese and emoji.
     */
    public function test_the_widest_payload_stays_under_the_push_librarys_padding_bound(): void
    {
        $author = Member::factory()->create(['name' => str_repeat('亜', 255)]);
        $recipient = $this->subscribed();
        $diary = Diary::factory()->create([
            'member_id' => $author->getKey(),
            'title' => str_repeat('亜', 300),
            'body' => str_repeat('😀', 300),
        ]);

        $recipient->notify((new WebPushNudge(['kind' => 'diary_posted', 'author_id' => $author->getKey(), 'diary_id' => $diary->getKey()], (int) $author->getKey()))->locale('ja'));

        $size = strlen((string) $this->webPushTransport->sent[0]['payload']);
        $this->assertLessThan(2820, $size, "payload is {$size} bytes");
    }

    /** @return array<string, array{string, string}> a member's name and a group's, each a character repeated */
    public static function wideNames(): array
    {
        return [
            'Japanese, at the width of the columns' => [str_repeat('亜', 255), str_repeat('亜', 64)],
            'letters JSON escapes to twelve bytes' => [str_repeat('𝒜', 64), str_repeat('𝒜', 64)],
        ];
    }

    #[DataProvider('wideNames')]
    public function test_the_body_gives_way_to_a_title_that_names_a_group(string $name, string $groupName): void
    {
        $author = Member::factory()->create(['name' => $name]);
        $recipient = $this->subscribed();
        $topic = GroupTopic::factory()->create([
            'group_id' => Group::factory()->create(['name' => $groupName])->getKey(),
            'name' => str_repeat('𝒜', 100),
            'body' => str_repeat('𝒜', 200),
        ]);

        $recipient->notify((new WebPushNudge(['kind' => 'group_topic_posted', 'topic_id' => $topic->getKey(), 'group_id' => $topic->group_id], (int) $author->getKey()))->locale('ja'));

        $payload = (string) $this->webPushTransport->sent[0]['payload'];
        $push = json_decode($payload, true);
        $this->assertLessThanOrEqual(2820, strlen($payload));
        $this->assertStringContainsString("{$name}さんが「{$groupName}」に新しい", $push['title']);
        $this->assertStringStartsWith('𝒜𝒜𝒜', $push['body']);
        $this->assertTrue(mb_check_encoding($push['body'], 'UTF-8'));
    }

    #[TestWith(['ja', 'group_topic_posted'])]
    #[TestWith(['en', 'group_topic_posted'])]
    #[TestWith(['ja', 'group_admin_transfer_requested'])]
    public function test_names_too_long_for_a_push_are_shortened_and_the_sentence_kept(string $locale, string $kind): void
    {
        $author = Member::factory()->create(['name' => str_repeat('😀', 255)]);
        $recipient = $this->subscribed();
        $topic = GroupTopic::factory()->create(['group_id' => Group::factory()->create(['name' => str_repeat('😀', 64)])->getKey(), 'name' => 'Agenda']);

        $recipient->notify((new WebPushNudge(['kind' => $kind, 'topic_id' => $topic->getKey(), 'group_id' => $topic->group_id], (int) $author->getKey()))->locale($locale));

        $payload = (string) $this->webPushTransport->sent[0]['payload'];
        $this->assertLessThanOrEqual(2820, strlen($payload));
        app()->setLocale($locale);
        $this->assertSame(
            NotificationKindLabel::for($kind, null, str_repeat('😀', 63).'…', str_repeat('😀', 64)),
            json_decode($payload, true)['title'],
        );
    }

    public function test_a_kind_with_nothing_to_quote_carries_the_sentence_alone(): void
    {
        $recipient = $this->subscribed();
        $requester = Member::factory()->create(['name' => 'Kaoru']);

        $recipient->notify(new WebPushNudge(['kind' => 'friend_requested', 'requester_id' => $requester->getKey()], (int) $requester->getKey()));

        $push = $this->pushesTo(self::ENDPOINT)[0];
        $this->assertSame(__(':name sent you a %friend% request.', ['name' => 'Kaoru']), $push['title']);
        $this->assertArrayNotHasKey('body', $push);
    }

    public function test_a_diary_hidden_from_the_recipient_before_the_send_is_not_quoted(): void
    {
        $recipient = $this->subscribed();
        $author = Member::factory()->create(['name' => 'Kaoru']);
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'title' => 'Secret', 'body' => 'Not for you']);
        $data = ['kind' => 'diary_posted', 'author_id' => $author->getKey(), 'diary_id' => $diary->getKey()];
        $diary->forceFill(['visibility' => Visibility::Private])->save();

        $recipient->notify(new WebPushNudge($data, (int) $author->getKey()));

        $push = $this->pushesTo(self::ENDPOINT)[0];
        $this->assertSame(__(':name posted a new %diary%.', ['name' => 'Kaoru']), $push['title']);
        $this->assertArrayNotHasKey('body', $push);
    }

    /** The fan-out writes rows through the same $member->notify(), so push rides along unchanged. */
    public function test_a_diary_broadcast_pushes_every_subscribed_recipient(): void
    {
        $author = Member::factory()->create(['name' => 'Kaoru']);
        $first = $this->subscribed('https://push.example.com/first');
        $second = $this->subscribed('https://push.example.com/second');
        $diary = Diary::factory()->create(['member_id' => $author->getKey(), 'title' => 'Lunch', 'body' => "First line\nSecond line"]);

        BroadcastDiaryPosted::dispatch((int) $diary->getKey());

        foreach ([$first, $second] as $member) {
            $this->assertSame(1, $member->notifications()->count());
        }
        $expected = __(':name posted a new %diary%.', ['name' => 'Kaoru']);
        foreach (['first', 'second'] as $endpoint) {
            $push = $this->pushesTo("https://push.example.com/{$endpoint}")[0];
            $this->assertSame($expected, $push['title']);
            $this->assertSame("Lunch\nFirst line Second line", $push['body']);
        }
    }

    public function test_an_expired_subscription_is_deleted_by_the_reports(): void
    {
        $recipient = $this->subscribed();
        $this->webPushTransport->answers(self::ENDPOINT, 410);

        $this->notifyOfMessage($recipient, Member::factory()->create());

        $this->assertSame(0, $recipient->pushSubscriptions()->count());
    }

    public function test_a_failing_transport_leaves_the_request_and_its_single_feed_row_intact(): void
    {
        Exceptions::fake();
        $author = $this->subscribed();
        $diary = Diary::factory()->create(['member_id' => $author->getKey()]);
        $this->webPushTransport->failsWith(new RuntimeException('push service unreachable'));

        $this->actingAs(Member::factory()->create())
            ->post("/diary/{$diary->getKey()}/comment/create", ['body' => 'Nice'])
            ->assertRedirect("/diary/{$diary->getKey()}");

        $this->assertSame(1, $author->notifications()->count());
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_failure_before_the_send_is_swallowed_the_same_way(): void
    {
        Exceptions::fake();
        $author = $this->subscribed();
        $diary = Diary::factory()->create(['member_id' => $author->getKey()]);
        // Breaks the subscription probe — a guard query, well before anything is dispatched.
        config(['webpush.model' => 'App\\NotAModel']);

        $this->actingAs(Member::factory()->create())
            ->post("/diary/{$diary->getKey()}/comment/create", ['body' => 'Nice'])
            ->assertRedirect("/diary/{$diary->getKey()}");

        $this->assertSame(1, $author->notifications()->count());
        Exceptions::assertReportedCount(1);
    }

    public function test_a_push_does_not_write_a_feed_row_or_push_again(): void
    {
        Exceptions::fake();
        $recipient = $this->subscribed();

        $this->notifyOfMessage($recipient, Member::factory()->create());

        // The nudge sends on WebPushChannel, so it cannot re-enter the database-channel filter —
        // and nothing was swallowed on the way, which is how a re-entry would show up here.
        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertCount(1, $this->webPushTransport->sent);
        Exceptions::assertNothingReported();
    }

    private function subscribed(string $endpoint = self::ENDPOINT): Member
    {
        $member = Member::factory()->create();
        $member->updatePushSubscription($endpoint, str_repeat('k', 87), str_repeat('a', 22), 'aes128gcm');

        return $member;
    }

    private function notifyOfMessage(Member $recipient, Member $sender, string $body = 'Hello'): void
    {
        $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey(), 'body' => $body]);
        // The receipt a send materializes: without it the notification's delivery-time check reads
        // this as a message that is not the recipient's, and nothing is delivered to push at all.
        $message->recipients()->create(['recipient_id' => $recipient->getKey()]);

        $recipient->notify(
            (new DirectMessageReceivedNotification($sender, $message))
                ->locale($recipient->locale ?? app()->getLocale()),
        );
    }
}
