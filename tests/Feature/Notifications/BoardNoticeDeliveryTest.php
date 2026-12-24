<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\Diary\DiaryCommentedNotification;
use App\Notifications\GroupEvent\EventCommentBroadcastNotification;
use App\Notifications\GroupEvent\EventCommentedNotification;
use App\Notifications\GroupEvent\EventPostedNotification;
use App\Notifications\GroupTopic\TopicCommentBroadcastNotification;
use App\Notifications\GroupTopic\TopicCommentedNotification;
use App\Notifications\GroupTopic\TopicPostedNotification;
use App\Support\Visibility;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Each notice waits on a real queue while something changes, and is then delivered (docs/internals/notifications.md, "Delivery-time re-checks"). */
class BoardNoticeDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const CHANNELS = ['mail', 'database'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
    }

    /** @return array<string, array{class-string<Notification>, bool}> the notice, and whether it goes to members alone */
    public static function boardNotices(): array
    {
        return [
            'topic' => [TopicPostedNotification::class, true],
            'topic comment, group' => [TopicCommentBroadcastNotification::class, true],
            'topic comment, reply' => [TopicCommentedNotification::class, false],
            'event' => [EventPostedNotification::class, true],
            'event comment, group' => [EventCommentBroadcastNotification::class, true],
            'event comment, reply' => [EventCommentedNotification::class, false],
        ];
    }

    #[DataProvider('boardNotices')]
    public function test_a_board_notice_follows_the_recipient_as_they_are_at_delivery(string $notice, bool $membersAlone): void
    {
        $leave = fn (Group $group, Member $recipient) => GroupMember::query()->where('group_id', $group->getKey())->where('member_id', $recipient->getKey())->delete();

        $this->assertSame([1, 1], $this->delivered($notice, TopicReadAccess::MembersOnly, fn () => null));
        $this->assertSame([0, 0], $this->delivered($notice, TopicReadAccess::MembersOnly, $leave));
        $this->assertSame($membersAlone ? [0, 0] : [1, 1], $this->delivered($notice, TopicReadAccess::Everyone, $leave));
        $this->assertSame([0, 0], $this->delivered($notice, TopicReadAccess::Everyone, fn (Group $group, Member $recipient, Member $actor) => $recipient->blocksMade()->attach($actor, ['created_at' => now()])));
        $this->assertSame([0, 0], $this->delivered($notice, TopicReadAccess::Everyone, fn (Group $group, Member $recipient) => $recipient->forceFill(['is_login_rejected' => true])->save()));
    }

    public function test_a_diary_comment_notice_follows_the_diary_as_it_is_at_delivery(): void
    {
        $deliver = function (Closure $meanwhile): array {
            [$owner, $recipient, $commenter] = Member::factory()->count(3)->create()->all();
            $diary = Diary::factory()->create(['member_id' => $owner->getKey()]);
            $comment = DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $commenter->getKey()]);

            return $this->deliver($recipient, new DiaryCommentedNotification($commenter, $diary, $comment, CommentReason::Related), fn () => $meanwhile($diary, $recipient, $commenter));
        };

        $this->assertSame([1, 1], $deliver(fn () => null));
        $this->assertSame([0, 0], $deliver(fn (Diary $diary) => $diary->update(['visibility' => Visibility::Private])));
        $this->assertSame([0, 0], $deliver(fn (Diary $diary, Member $recipient, Member $commenter) => $commenter->blocksMade()->attach($recipient, ['created_at' => now()])));
    }

    /**
     * @param  class-string<Notification>  $notice
     * @return array{int, int}
     */
    private function delivered(string $notice, TopicReadAccess $read, Closure $meanwhile): array
    {
        $group = Group::factory()->create(['topic_read_access' => $read]);
        [$recipient, $actor] = Member::factory()->count(2)->create()->all();
        foreach ([$recipient, $actor] as $member) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        }

        $by = ['group_id' => $group->getKey(), 'member_id' => $actor->getKey()];
        $topic = GroupTopic::factory()->create($by);
        $event = GroupEvent::factory()->create($by);
        $topicComment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $actor->getKey()]);
        $eventComment = GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $actor->getKey()]);

        return $this->deliver($recipient, match ($notice) {
            TopicPostedNotification::class => new $notice($group, $topic, $actor, self::CHANNELS),
            TopicCommentBroadcastNotification::class => new $notice($group, $topic, $topicComment, $actor, self::CHANNELS),
            TopicCommentedNotification::class => new $notice($actor, $topic, $topicComment, CommentReason::Related),
            EventPostedNotification::class => new $notice($group, $event, $actor, self::CHANNELS),
            EventCommentBroadcastNotification::class => new $notice($group, $event, $eventComment, $actor, self::CHANNELS),
            EventCommentedNotification::class => new $notice($actor, $event, $eventComment, CommentReason::Related),
        }, fn () => $meanwhile($group, $recipient, $actor));
    }

    /** @return array{int, int} the mails sent and the feed rows written */
    private function deliver(Member $recipient, Notification $notification, Closure $meanwhile): array
    {
        $transport = app('mailer')->getSymfonyTransport();
        $transport->flush();

        $recipient->notify($notification);
        $this->assertSame(2, DB::table('jobs')->count());
        $meanwhile();
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        return [$transport->messages()->count(), $recipient->notifications()->count()];
    }
}
