<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Actions\MarkTalkRead;
use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Features\GroupTalk\GroupTalkRoomNotificationRows;
use App\Features\GroupTalk\Queries\GroupTalkBroadcastRecipients;
use App\Features\GroupTalk\TalkReadCursor;
use App\Features\GroupTopic\TopicReadAccess;
use App\Jobs\BroadcastGroupMessagePosted;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMessagePostedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\ReadsBroadcasts;
use Tests\Concerns\SqliteBindLimit;

class TalkNewMessageNotificationTest extends TalkTestCase
{
    use ReadsBroadcasts;
    use SqliteBindLimit;

    protected function setUp(): void
    {
        parent::setUp();

        // Self-contained mailer: sentMailCount() reads the array transport's buffer, and the
        // environment's MAIL_MAILER must not decide whether that exists.
        config(['mail.default' => 'array']);
        Mail::forgetMailers();
    }

    private function notifyEveryMessage(): void
    {
        $this->setSnsSetting(SnsSettingKey::GroupTalkNotifyDefault, GroupTalkNotifyMode::All->value);
    }

    private function joined(Group $group, string $name = 'Bob'): Member
    {
        $member = Member::factory()->create(['name' => $name]);
        DB::table('group_members')->insert([
            'group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'role' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $member;
    }

    /** A message written straight into the room, so the broadcast can be run deliberately. */
    private function message(Group $group, Member $author, string $body = 'anyone about?'): GroupMessage
    {
        return GroupMessage::factory()->create([
            'group_id' => $group->getKey(), 'member_id' => $author->getKey(), 'body' => $body,
        ]);
    }

    /** @param list<int> $mentionedMemberIds */
    private function broadcast(GroupMessage $message, array $mentionedMemberIds = []): void
    {
        app()->call([new BroadcastGroupMessagePosted((int) $message->getKey(), $mentionedMemberIds), 'handle']);
    }

    private function choose(Group $group, Member $member, string $level): void
    {
        DB::table('group_members')
            ->where('group_id', $group->getKey())->where('member_id', $member->getKey())
            ->update(['talk_notify_level' => $level]);
    }

    private function readUpTo(Member $member, GroupMessage $message): void
    {
        TalkReadCursor::advance(
            (int) $message->group_id,
            (int) $member->getKey(),
            CarbonImmutable::instance($message->created_at),
            (int) $message->getKey(),
        );
    }

    /** @return Collection<int, DatabaseNotification> */
    private function roomRows(Member $member, Group $group)
    {
        return app(GroupTalkRoomNotificationRows::class)->rowsFor((int) $member->getKey(), (int) $group->getKey());
    }

    /** @return Closure(): int the statements that wrote feed rows since */
    private function countInserts(): Closure
    {
        $written = 0;
        DB::listen(function (QueryExecuted $query) use (&$written): void {
            $written += (int) preg_match('/^insert into .notifications./', $query->sql);
        });

        return function () use (&$written): int {
            return $written;
        };
    }

    /** Mails that reached the transport (mail.default=array), which Mail::fake() would not see. */
    private function sentMailCount(): int
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->count();
    }

    public function test_a_mentions_only_site_with_nobody_opted_in_never_walks_the_room(): void
    {
        Notification::fake();
        $group = $this->group();
        $author = $this->memberOf($group);
        $this->joined($group);
        $message = $this->message($group, $author);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->broadcast($message);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);
        $this->assertNotEmpty($queries, 'the job must have run — an empty log would pass the check below for free');
        $this->assertSame(
            [1, 0],
            [$queries->filter(fn (string $query): bool => str_contains($query, 'talk_notify_level'))->count(), $queries->filter(fn (string $query): bool => str_contains($query, 'member_blocks'))->count()],
            'a mentions-only site must exit after asking whether anyone wants every message, before the audience query',
        );
    }

    public function test_a_member_who_opted_in_is_reached_on_a_mentions_only_site(): void
    {
        Notification::fake();
        $group = $this->group();
        $author = $this->memberOf($group);
        $optedIn = $this->joined($group);
        $bystander = $this->joined($group, 'Carol');
        $optedIn->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web, true);

        $this->broadcast($this->message($group, $author));

        $this->assertSame(['database'], $this->channelsTold($optedIn, GroupTalkMessagePostedNotification::class));
        $this->assertSame([], $this->channelsTold($bystander, GroupTalkMessagePostedNotification::class));
    }

    public function test_every_unmuted_member_is_reached_when_the_site_notifies_of_every_message(): void
    {
        Notification::fake();
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $other = $this->joined($group, 'Carol');

        $this->broadcast($this->message($group, $author));

        foreach ([$reader, $other] as $recipient) {
            $this->assertSame(['database'], $this->channelsTold($recipient, GroupTalkMessagePostedNotification::class));
        }
        $this->assertSame([], $this->channelsTold($author, GroupTalkMessagePostedNotification::class));
    }

    public function test_a_mentioned_member_is_not_told_twice(): void
    {
        Notification::fake();
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $mentioned = $this->joined($group);
        $other = $this->joined($group, 'Carol');

        $this->broadcast($this->message($group, $author), [(int) $mentioned->getKey()]);

        $this->assertSame([], $this->channelsTold($mentioned, GroupTalkMessagePostedNotification::class));
        $this->assertNotSame([], $this->channelsTold($other, GroupTalkMessagePostedNotification::class));
    }

    public function test_a_member_who_quieted_the_room_hears_nothing(): void
    {
        Notification::fake();
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $quiet = $this->joined($group);
        $this->choose($group, $quiet, 'mentions');

        $this->broadcast($this->message($group, $author));

        $this->assertSame([], $this->channelsTold($quiet, GroupTalkMessagePostedNotification::class));
    }

    /** The audience query itself, not just the delivery gate that runs after it. */
    public function test_the_audience_query_leaves_out_a_member_who_quieted_the_room(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $quiet = $this->joined($group);
        $listening = $this->joined($group, 'Carol');
        $this->choose($group, $quiet, 'mentions');

        $audience = app(GroupTalkBroadcastRecipients::class)->viewers($group, $author)->pluck('id')->all();

        $this->assertSame([$listening->getKey()], $audience);
    }

    public function test_a_room_set_to_every_message_outranks_the_settings_and_leaves_mail_to_them(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        [$chose, $refused, $elsewhere] = [$this->joined($group), $this->joined($group, 'Carol'), $this->joined($group, 'Dave')];
        $this->choose($group, $chose, 'all');
        $this->choose($group, $refused, 'all');
        DB::table('group_members')->insert(['group_id' => $this->group()->getKey(), 'member_id' => $elsewhere->getKey(), 'role' => 1, 'talk_notify_level' => 'all', 'created_at' => now(), 'updated_at' => now()]);

        $this->broadcast($this->message($group, $author));

        $this->assertSame([1, 1, 0], array_map(fn (Member $member): int => $this->roomRows($member, $group)->count(), [$chose, $refused, $elsewhere]));
        $this->assertSame(0, $this->sentMailCount());

        $this->notifyEveryMessage();
        $refused->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web, false);
        $newest = $this->message($group, $author, 'again');
        $this->broadcast($newest);

        $this->assertSame((int) $newest->getKey(), $this->roomRows($refused, $group)->first()->data['message_id']);
    }

    public function test_banned_and_blocked_members_are_excluded(): void
    {
        Notification::fake();
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $banned = $this->joined($group);
        $blocked = $this->joined($group, 'Carol');
        $banned->forceFill(['is_login_rejected' => true])->save();
        DB::table('member_blocks')->insert(['blocker_id' => $blocked->getKey(), 'blocked_id' => $author->getKey(), 'created_at' => now()]);

        $this->broadcast($this->message($group, $author));

        $this->assertSame([], $this->channelsTold($banned, GroupTalkMessagePostedNotification::class));
        $this->assertSame([], $this->channelsTold($blocked, GroupTalkMessagePostedNotification::class));
    }

    public function test_a_member_who_already_read_the_message_is_not_told_about_it(): void
    {
        Notification::fake();
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $behind = $this->joined($group, 'Carol');
        $message = $this->message($group, $author);
        $this->readUpTo($reader, $message);

        $this->broadcast($message);

        $this->assertSame([], $this->channelsTold($reader, GroupTalkMessagePostedNotification::class));
        $this->assertNotSame([], $this->channelsTold($behind, GroupTalkMessagePostedNotification::class));
    }

    public function test_an_explicit_off_row_wins_over_a_loud_site(): void
    {
        Notification::fake();
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $quiet = $this->joined($group);
        $quiet->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web, false);

        $this->broadcast($this->message($group, $author));

        $this->assertSame([], $this->channelsTold($quiet, GroupTalkMessagePostedNotification::class));
    }

    public function test_mail_needs_an_explicit_opt_in_and_an_address(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $byMail = $this->joined($group);
        $byMail->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail, true);
        $silent = $this->joined($group, 'Carol');
        // Opted in but login-impossible: the feed row still lands, the mail cannot.
        $noAddress = $this->joined($group, 'Dave');
        $noAddress->forceFill(['email' => null])->save();
        $noAddress->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail, true);

        $this->broadcast($this->message($group, $author));

        $this->assertSame(1, $this->sentMailCount());
        foreach ([$byMail, $silent, $noAddress] as $member) {
            $this->assertCount(1, $this->roomRows($member, $group));
        }
    }

    public function test_the_admin_template_switch_keeps_the_feed_row(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $byMail = $this->joined($group);
        $byMail->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail, true);
        DB::table('mail_templates')->insert(['key' => MailTemplate::GroupTalkMessageNotified->value, 'is_enabled' => false]);
        app(MailTemplateService::class)->clearCache();

        $this->broadcast($this->message($group, $author));

        $this->assertSame(0, $this->sentMailCount());
        $this->assertCount(1, $this->roomRows($byMail, $group));
    }

    public function test_an_ai_account_gets_the_row_but_no_mail(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $ai = Member::factory()->aiAccount()->create(['name' => 'Assistant']);
        DB::table('group_members')->insert([
            'group_id' => $group->getKey(), 'member_id' => $ai->getKey(), 'role' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ai->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail, true);

        $this->broadcast($this->message($group, $author));

        $this->assertCount(1, $this->roomRows($ai, $group));
        $this->assertSame(0, $this->sentMailCount());
    }

    /** @return array<string, array{0: string}> */
    public static function changedAfterEnqueue(): array
    {
        return [
            'wants only mentions' => ['mentions'],
            'wants nothing' => ['none'],
            'left the group' => ['leave'],
            'read the message' => ['read'],
        ];
    }

    #[DataProvider('changedAfterEnqueue')]
    public function test_should_send_re_evaluates_at_delivery_time(string $change): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $target = $this->joined($group);
        $message = $this->message($group, $author);
        $notification = new GroupTalkMessagePostedNotification($author, $message, ['database']);

        $this->assertTrue($notification->shouldSend($target, 'database'));

        match ($change) {
            'mentions', 'none' => $this->choose($group, $target, $change),
            'leave' => DB::table('group_members')->where('member_id', $target->getKey())->delete(),
            'read' => $this->readUpTo($target, $message),
        };

        $this->assertFalse($notification->shouldSend($target->fresh(), 'database'));
    }

    public function test_the_feed_row_carries_the_author_the_group_and_the_message(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $message = $this->message($group, $author);

        $this->broadcast($message);

        $row = $this->roomRows($reader, $group)->sole();
        $this->assertSame(GroupTalkMessagePostedNotification::class, $row->type);
        $this->assertSame([
            'kind' => 'group_talk_new_message',
            'author_id' => $author->getKey(),
            'group_id' => $group->getKey(),
            'message_id' => $message->getKey(),
        ], $row->data);
    }

    public function test_a_busy_room_leaves_one_row_and_still_writes_each_time(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);

        $written = $this->countInserts();

        $this->broadcast($this->message($group, $author, 'one'));
        // Read in between: the replaced row goes whether or not it was read.
        app(GroupTalkRoomNotificationRows::class)->markRead((int) $reader->getKey(), (int) $group->getKey());
        $this->broadcast($this->message($group, $author, 'two'));
        $this->broadcast($this->message($group, $author, 'three'));

        $this->assertSame(3, $written());
        $rows = $this->roomRows($reader, $group);
        $this->assertCount(1, $rows);
        $this->assertSame('three', GroupMessage::find($rows->first()->data['message_id'])->body);
    }

    /** Delivered in reverse, as a second worker can: the late row is written and then gives way. */
    public function test_an_older_message_delivered_late_leaves_the_newer_messages_row(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $older = $this->message($group, $author, 'older');
        $newer = $this->message($group, $author, 'newer');

        $written = $this->countInserts();

        $this->broadcast($newer);
        // A second apart, so a rank by delivery time would keep the late row.
        $this->travel(1)->seconds();
        $this->broadcast($older);

        $this->assertSame(2, $written());
        $this->assertSame('newer', GroupMessage::find($this->roomRows($reader, $group)->sole()->data['message_id'])->body);
    }

    /** Written higher id first, so on SQLite the order the query returns them in would spare the other one. */
    public function test_two_rows_for_one_message_keep_the_higher_row_id(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $message = $this->message($group, $author);
        $higher = 'ffffffff-0000-4000-8000-000000000000';
        foreach ([$higher, '00000000-0000-4000-8000-000000000000'] as $id) {
            $reader->notifications()->create([
                'id' => $id,
                'type' => GroupTalkMessagePostedNotification::class,
                'data' => ['group_id' => $group->getKey(), 'message_id' => $message->getKey()],
            ]);
        }

        app(GroupTalkRoomNotificationRows::class)->keepNewest([(int) $reader->getKey()], (int) $group->getKey());

        $this->assertSame($higher, $this->roomRows($reader, $group)->sole()->getKey());
    }

    public function test_a_second_room_keeps_its_own_row(): void
    {
        $this->notifyEveryMessage();
        $reader = Member::factory()->create();
        $rooms = [];
        foreach (['a', 'b'] as $name) {
            $group = $this->group();
            $author = $this->memberOf($group);
            DB::table('group_members')->insert([
                'group_id' => $group->getKey(), 'member_id' => $reader->getKey(), 'role' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->broadcast($this->message($group, $author, $name));
            $rooms[] = $group;
        }

        foreach ($rooms as $group) {
            $this->assertCount(1, $this->roomRows($reader, $group));
        }
    }

    public function test_a_mark_all_read_leaves_the_next_message_a_row_of_its_own(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);

        $this->broadcast($this->message($group, $author, 'one'));
        $this->actingAs($reader)->from('/notifications')->post('/notifications/read-all');
        $this->broadcast($this->message($group, $author, 'two'));

        $rows = $this->roomRows($reader, $group);
        $this->assertCount(1, $rows);
        $this->assertNull($rows->first()->read_at);
    }

    /** @return array<string, array{0: string}> */
    public static function waysToReadTheRoom(): array
    {
        return [
            'the page reports what it rendered' => ['http'],
            'the digest catch-up' => ['catchUp'],
            'the mark-read action (what MCP calls)' => ['action'],
            'a read whose cursor does not move' => ['alreadyCurrent'],
            'posting into the room' => ['post'],
        ];
    }

    #[DataProvider('waysToReadTheRoom')]
    public function test_reading_the_room_marks_its_row_read(string $way): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $message = $this->message($group, $author);
        $this->broadcast($message);

        $this->assertNull($this->roomRows($reader, $group)->sole()->read_at);

        match ($way) {
            'http' => $this->actingAs($reader)
                ->postJson("/groups/{$group->getKey()}/talk/read", ['messageId' => $message->getKey()])
                ->assertNoContent(),
            'catchUp' => $this->actingAs($reader)
                ->postJson("/groups/{$group->getKey()}/talk/read", [])
                ->assertNoContent(),
            'action' => app(MarkTalkRead::class)($reader, $group, (int) $message->getKey()),
            'alreadyCurrent' => (function () use ($reader, $group, $message): void {
                // Cursor already past it, so the read moves nothing — the row must still be marked.
                $this->readUpTo($reader, $message);
                app(MarkTalkRead::class)($reader, $group, (int) $message->getKey());
            })(),
            'post' => app(CreateGroupMessage::class)($reader, $group, 'me too'),
        };

        $this->assertNotNull($this->roomRows($reader, $group)->sole()->read_at);
    }

    public function test_a_read_through_an_earlier_message_leaves_a_newer_messages_row_unread(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $first = $this->message($group, $author);
        $this->travel(1)->seconds();
        $this->broadcast($this->message($group, $author, 'and another'));

        $this->actingAs($reader)
            ->postJson("/groups/{$group->getKey()}/talk/read", ['messageId' => $first->getKey()])
            ->assertNoContent();

        $this->assertNull($this->roomRows($reader, $group)->sole()->read_at);
    }

    public function test_a_row_whose_message_is_gone_is_spent_by_reading_the_room(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $kept = $this->message($group, $author);
        $this->travel(1)->seconds();
        $gone = $this->message($group, $author, 'never mind');
        $this->broadcast($gone);
        $gone->delete();

        app(MarkTalkRead::class)($reader, $group, (int) $kept->getKey());

        $this->assertNotNull($this->roomRows($reader, $group)->sole()->read_at);
    }

    public function test_reporting_a_message_deleted_before_the_report_spends_its_row_and_no_newer_one(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $gone = $this->message($group, $author, 'never mind');
        $this->broadcast($gone);
        $gone->delete();

        $this->actingAs($reader)
            ->postJson("/groups/{$group->getKey()}/talk/read", ['messageId' => $gone->getKey()])
            ->assertNotFound();
        $this->assertNotNull($this->roomRows($reader, $group)->sole()->read_at);

        $this->travel(1)->seconds();
        $later = $this->message($group, $author, 'still here');
        $this->broadcast($later);
        $this->actingAs($reader)
            ->postJson("/groups/{$group->getKey()}/talk/read", ['messageId' => $gone->getKey()])
            ->assertNotFound();
        $this->assertNull($this->roomRows($reader, $group)->sole()->read_at);
    }

    public function test_the_feed_row_opens_the_room(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $this->broadcast($this->message($group, $author));
        $row = $this->roomRows($reader, $group)->sole();

        // The room, with no ?m=: talk opens on the unread boundary, which is where the reader wants
        // to arrive.
        $this->actingAs($reader)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect("/groups/{$group->getKey()}/talk");
    }

    public function test_the_feed_row_falls_back_when_the_room_is_no_longer_readable(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $this->broadcast($this->message($group, $author));
        $row = $this->roomRows($reader, $group)->sole();

        $group->forceFill(['topic_read_access' => TopicReadAccess::MembersOnly])->save();
        DB::table('group_members')->where('member_id', $reader->getKey())->delete();

        $this->actingAs($reader)->post("/notifications/{$row->getKey()}/open")
            ->assertRedirect(route('notifications.index'));
    }

    public function test_a_failing_replace_is_reported_and_leaves_the_new_row_intact(): void
    {
        Exceptions::fake();
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);

        $rows = app(GroupTalkRoomNotificationRows::class);
        $this->app->instance(GroupTalkRoomNotificationRows::class, new class extends GroupTalkRoomNotificationRows
        {
            public function keepNewest(array $memberIds, int $groupId): void
            {
                throw new RuntimeException('the feed is unavailable');
            }
        });

        $this->broadcast($this->message($group, $author));

        Exceptions::assertReported(RuntimeException::class);
        $this->assertCount(1, $rows->rowsFor((int) $reader->getKey(), (int) $group->getKey()));
    }

    public function test_a_room_read_while_its_rows_are_written_leaves_no_unread_row(): void
    {
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $reader = $this->joined($group);
        $other = $this->joined($group, 'Carol');
        $message = $this->message($group, $author);
        DB::listen(function (QueryExecuted $query) use ($reader, $message): void {
            if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'notifications')) {
                $this->readUpTo($reader, $message);
            }
        });

        $this->broadcast($message);

        $this->assertNotNull($this->roomRows($reader, $group)->sole()->read_at);
        $this->assertNull($this->roomRows($other, $group)->sole()->read_at);
    }

    public function test_an_explicit_choice_holds_in_a_full_chunk(): void
    {
        Notification::fake();
        $this->notifyEveryMessage();
        $group = $this->group();
        $author = $this->memberOf($group);
        $ids = $this->manyMembers(1000, $group);
        $last = Member::query()->findOrFail(end($ids));
        $last->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web, false);
        $message = $this->message($group, $author);

        $this->withinSqliteBindLimit(fn () => $this->broadcast($message));

        $this->assertDatabaseCount('notifications', 999);
        $this->assertSame([], $this->channelsTold($last, GroupTalkMessagePostedNotification::class));
    }
}
