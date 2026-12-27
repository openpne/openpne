<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\Actions\MarkTalkRead;
use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Notifications\GroupTalk\GroupTalkMessagePostedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\SnsSettingKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;

class TalkReplyNotificationTest extends TalkTestCase
{
    private Group $group;

    private Member $asker;

    private Member $replier;

    private GroupMessage $question;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = $this->group();
        $this->asker = $this->memberOf($this->group);
        $this->replier = $this->memberOf($this->group);
        $this->question = $this->say($this->asker, 'Shall we meet?');
        $this->asker->setNotificationSetting(NotificationKind::GroupTalkReply, NotificationChannel::Mail, true);
    }

    /** @param array<string, mixed> $with */
    private function say(Member $member, string $body, ?GroupMessage $inReplyTo = null, array $with = []): GroupMessage
    {
        $this->actingAs($member)->postJson("/groups/{$this->group->getKey()}/talk", [
            'body' => $body, ...($inReplyTo === null ? [] : ['reply_to_message_id' => $inReplyTo->getKey()]), ...$with,
        ])->assertCreated();

        return GroupMessage::query()->latest('id')->firstOrFail();
    }

    private function choose(string $level): void
    {
        $this->actingAs($this->asker)->postJson("/groups/{$this->group->getKey()}/talk/notify", ['level' => $level])->assertNoContent();
    }

    /** @return list<array{string, ?string}> */
    private function rows(Member $member): array
    {
        return array_values($member->notifications()->get()->map(static fn ($row): array => [$row->type, $row->data['reason'] ?? null])->all());
    }

    private function mails(): int
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->count();
    }

    public function test_the_member_replied_to_is_told_and_nobody_else(): void
    {
        $bystander = $this->memberOf($this->group);

        $reply = $this->say($this->replier, 'Yes, at noon', $this->question);

        $row = $this->asker->notifications()->sole();
        $this->assertSame(GroupTalkMentionedNotification::class, $row->type);
        $this->assertEquals([
            'kind' => 'group_talk_mention', 'reason' => 'reply', 'author_id' => $this->replier->getKey(),
            'group_id' => $this->group->getKey(), 'message_id' => $reply->getKey(),
        ], $row->data);
        $this->assertSame([], $this->rows($bystander));
        $this->assertSame([], $this->rows($this->replier));

        $mail = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertStringContainsString('replied to you', $mail->getSubject());
        $this->assertStringContainsString('replied to your message', $mail->getTextBody());
        $this->assertStringContainsString("talk?m={$reply->getKey()}", $mail->getTextBody());
    }

    public function test_a_member_who_chose_nothing_gets_no_mail(): void
    {
        $this->say($this->replier, 'And you?', $this->say($this->memberOf($this->group), 'I am in'));

        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(0, $this->mails());
    }

    public function test_replying_to_oneself_or_to_a_withdrawn_member_tells_nobody(): void
    {
        $this->say($this->asker, 'Anyone?', $this->question);
        $this->question->forceFill(['member_id' => null])->save();
        $this->say($this->replier, 'Too late', $this->question);

        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame(0, $this->mails());
    }

    public function test_a_reply_that_names_the_member_too_is_one_mention(): void
    {
        $this->say($this->replier, '@'.$this->asker->name.' yes', $this->question, [
            'mentions' => [['member_id' => $this->asker->getKey(), 'offset' => 0, 'length' => mb_strlen($this->asker->name) + 1]],
        ]);

        $this->assertSame([[GroupTalkMentionedNotification::class, null]], $this->rows($this->asker));
        $this->assertSame(1, $this->mails());
    }

    /** @return array<string, array{string, bool}> */
    public static function levels(): array
    {
        return ['all' => ['all', true], 'mentions' => ['mentions', true], 'none' => ['none', false]];
    }

    #[DataProvider('levels')]
    public function test_the_choice_for_the_room_decides(string $level, bool $told): void
    {
        $this->setSnsSetting(SnsSettingKey::GroupTalkNotifyDefault, GroupTalkNotifyMode::All->value);
        $this->choose($level);

        $this->say($this->replier, 'Yes', $this->question);

        $this->assertSame($told ? [[GroupTalkMentionedNotification::class, 'reply']] : [], $this->rows($this->asker), 'and never the notice of every message beside it');
    }

    public function test_a_member_who_blocks_the_replier_is_not_told(): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $this->asker->getKey(), 'blocked_id' => $this->replier->getKey(), 'created_at' => now()]);

        $this->say($this->replier, 'Yes', $this->question);

        $this->assertSame([], $this->rows($this->asker));
    }

    /** @return array<string, array{bool}> */
    public static function addressedBy(): array
    {
        return ['a reply' => [true], 'a mention' => [false]];
    }

    #[DataProvider('addressedBy')]
    public function test_who_turned_these_off_but_wants_every_message_still_hears_of_it(bool $reply): void
    {
        foreach (NotificationChannel::cases() as $channel) {
            $this->asker->setNotificationSetting($reply ? NotificationKind::GroupTalkReply : NotificationKind::GroupTalkMention, $channel, false);
        }
        $send = fn () => $reply ? $this->say($this->replier, 'Yes', $this->question) : $this->say($this->replier, '@'.$this->asker->name, null, [
            'mentions' => [['member_id' => $this->asker->getKey(), 'offset' => 0, 'length' => mb_strlen($this->asker->name) + 1]],
        ]);
        $send();
        $this->assertSame([], $this->rows($this->asker));

        $this->asker->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web, true);
        $send();

        $this->assertSame([[GroupTalkMentionedNotification::class, $reply ? 'reply' : null]], $this->rows($this->asker));
        $this->assertSame(0, $this->mails());

        $this->choose('mentions');
        $send();
        $this->assertCount(1, $this->rows($this->asker));
    }

    public function test_it_waits_and_is_dropped_on_every_channel_once_read(): void
    {
        Notification::fake();
        $reply = $this->say($this->replier, 'Yes', $this->question);
        $waiting = Notification::sent($this->asker, GroupTalkMentionedNotification::class)->sole();
        $this->assertNotNull($waiting->delay);
        Notification::assertNotSentTo($this->asker, GroupTalkMessagePostedNotification::class);
        // As a worker has it.
        $waiting = unserialize(serialize($waiting));
        $this->assertTrue($waiting->shouldSend($this->asker, 'database'));
        $this->assertTrue($waiting->shouldSend($this->asker, 'mail'));

        app(MarkTalkRead::class)($this->asker, $this->group, (int) $reply->getKey());

        $this->assertFalse($waiting->shouldSend($this->asker->fresh(), 'database'));
        $this->assertFalse($waiting->shouldSend($this->asker->fresh(), 'mail'));
    }

    public function test_it_stands_when_the_message_replied_to_is_gone(): void
    {
        $reply = $this->say($this->replier, 'Yes', $this->question);
        $this->question->delete();

        // The notice of every message left them out, so dropping this one would leave them with none.
        $this->assertTrue(GroupTalkMentionedNotification::ofReply($this->replier, $reply)->shouldSend($this->asker, 'mail'));
    }

    /** @return array<string, array{MailTemplate, string}> */
    public static function templates(): array
    {
        return [
            'the reply template off' => [MailTemplate::GroupTalkReplyNotified, 'posted in'],
            'the template of every message off' => [MailTemplate::GroupTalkMessageNotified, ''],
        ];
    }

    #[DataProvider('templates')]
    public function test_who_is_mailed_every_message_only_is_mailed_by_that_template(MailTemplate $off, string $subject): void
    {
        $this->asker->setNotificationSetting(NotificationKind::GroupTalkReply, NotificationChannel::Mail, false);
        $this->asker->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail, true);
        DB::table('mail_templates')->insert(['key' => $off->value, 'is_enabled' => false]);
        app(MailTemplateService::class)->clearCache();

        $this->say($this->replier, 'Yes', $this->question);

        $this->assertSame($subject === '' ? 0 : 1, $this->mails());
        if ($subject !== '') {
            $this->assertStringContainsString($subject, Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getSubject());
        }
    }

    public function test_a_reply_of_a_picture_alone_says_so_in_the_mail(): void
    {
        $this->actingAs($this->replier)->post("/groups/{$this->group->getKey()}/talk", [
            'images' => [UploadedFile::fake()->image('a.png', 20, 20)], 'reply_to_message_id' => $this->question->getKey(),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertStringContainsString("\n\nImage\n\n", str_replace("\r", '', Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getTextBody()));
    }

    public function test_without_a_worker_the_mail_does_not_wait_for_another_request(): void
    {
        config(['queue.default' => 'deferred']);

        $this->say($this->replier, 'Yes', $this->question);
        $this->app->make(DeferredCallbackCollection::class)->invoke();

        $this->assertSame(1, $this->mails());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_mention_queued_before_replies_were_told_is_still_a_mention(): void
    {
        $message = $this->say($this->replier, 'Hello');
        // A job written before the property was there has nothing of that name.
        $queued = serialize(new GroupTalkMentionedNotification($this->replier, $message));
        $this->assertStringNotContainsString('isReply', $queued);

        $this->assertArrayNotHasKey('reason', unserialize($queued)->toArray($this->asker));
    }

    public function test_reading_the_room_reads_the_row(): void
    {
        $reply = $this->say($this->replier, 'Yes', $this->question);
        $this->assertSame(1, $this->asker->unreadNotifications()->count());

        app(MarkTalkRead::class)($this->asker, $this->group, (int) $reply->getKey());

        $this->assertSame(0, $this->asker->unreadNotifications()->count());
    }
}
