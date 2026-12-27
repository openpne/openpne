<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\GroupRole;
use App\Features\GroupEvent\Actions\SubmitEventComment;
use App\Features\GroupEvent\Events\EventCommentPosted;
use App\Features\GroupTopic\TopicReadAccess;
use App\Jobs\BroadcastEventCommentPosted;
use App\Listeners\GroupEvent\NotifyEventCommentPosted;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\GroupEvent\EventCommentBroadcastNotification;
use App\Notifications\GroupEvent\EventCommentedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ReadsBroadcasts;
use Tests\Concerns\SqliteBindLimit;

/** Who is told of a comment on an event, and as what. The conditions shared with topics are in the topic tests. */
class EventCommentNoticesTest extends GroupEventTestCase
{
    use ReadsBroadcasts;
    use SqliteBindLimit;

    /** @return array<string, string> the reason each was told for, by name, of a new comment by $commenter */
    private function told(GroupEvent $event, Member $commenter): array
    {
        $comment = $this->comment($event, $commenter, ['number' => 99]);
        app(NotifyEventCommentPosted::class)->handle(new EventCommentPosted($event, $comment, $commenter));

        $rows = DB::table('notifications')->where('type', EventCommentedNotification::class)->get();
        $told = [];
        foreach ($rows as $row) {
            $name = Member::findOrFail($row->notifiable_id)->name;
            $this->assertArrayNotHasKey($name, $told, 'told twice');
            $told[$name] = json_decode($row->data, true)['reason'];
        }
        ksort($told);

        return $told;
    }

    private function named(string $name): Member
    {
        return $this->joined(attributes: ['name' => $name]);
    }

    public function test_the_author_hears_of_a_reply_and_the_other_commenters_of_a_related_one_once_each(): void
    {
        $event = $this->event(['member_id' => ($author = $this->named('author'))->getKey()]);
        $commenter = $this->named('commenter');
        // Has left the group since, but everyone may read this board.
        $left = Member::factory()->create(['name' => 'left']);
        foreach ([$other = $this->named('other'), $other, $author, $commenter, $left] as $by) {
            $this->comment($event, $by);
        }

        $this->assertSame(
            ['author' => CommentReason::Reply->value, 'left' => CommentReason::Related->value, 'other' => CommentReason::Related->value],
            $this->told($event, $commenter),
        );
    }

    public function test_an_author_who_comments_tells_only_the_others(): void
    {
        $event = $this->event(['member_id' => ($author = $this->named('author'))->getKey()]);
        $this->comment($event, $this->named('other'));

        $this->assertSame(['other' => CommentReason::Related->value], $this->told($event, $author));
    }

    public function test_each_is_judged_as_of_now(): void
    {
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $event = $this->event(['member_id' => Member::factory()->create(['name' => 'author who left'])->getKey()]);
        $commenter = $this->named('commenter');
        foreach ([
            $this->named('member'),
            Member::factory()->create(['name' => 'left']),
            $banned = $this->named('banned'),
            $blocking = $this->named('blocks the commenter'),
            $shunned = $this->named('blocked by the commenter'),
        ] as $by) {
            $this->comment($event, $by);
        }
        $banned->forceFill(['is_login_rejected' => true])->save();
        $this->block($blocking, $commenter);
        $this->block($commenter, $shunned);

        $this->assertSame(['member' => CommentReason::Related->value], $this->told($event, $commenter));
    }

    public function test_a_comment_sent_tells_them_by_mail_and_on_the_site(): void
    {
        Notification::fake();
        [$author, $earlier, $commenter] = [$this->joined(), $this->joined(), $this->joined()];
        $event = $this->event(['member_id' => $author->getKey()]);
        $this->comment($event, $earlier);

        app(SubmitEventComment::class)($commenter, $event, 'hello', [], toggleRoster: false);

        $as = fn (CommentReason $reason) => fn (EventCommentedNotification $notification, array $channels): bool => $notification->reason === $reason && $channels === ['mail', 'database'];
        Notification::assertSentTo($author, EventCommentedNotification::class, $as(CommentReason::Reply));
        Notification::assertSentTo($earlier, EventCommentedNotification::class, fn (EventCommentedNotification $notification) => $notification->reason === CommentReason::Related);
        Notification::assertNotSentTo($commenter, EventCommentedNotification::class);
    }

    public function test_an_exclusion_past_999_members_still_reaches_the_rest(): void
    {
        Notification::fake();
        [$author, $commenter, $general] = [$this->joined(), $this->joined(GroupRole::Member), $this->joined()];
        $event = $this->event(['member_id' => $author->getKey()]);
        $comment = $this->comment($event, $commenter);
        $excluded = [...$this->manyMembers(1000, $this->group), (int) $author->getKey(), (int) $commenter->getKey()];
        $job = new BroadcastEventCommentPosted((int) $event->getKey(), (int) $comment->getKey(), (int) $commenter->getKey(), $excluded);

        $this->withinSqliteBindLimit(fn () => app()->call([$job, 'handle']));

        Notification::assertSentTimes(EventCommentBroadcastNotification::class, 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertNotSame([], $this->channelsTold($general, EventCommentBroadcastNotification::class));
    }
}
