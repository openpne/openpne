<?php

namespace Tests\Feature\GroupEvent\Queries;

use App\Features\GroupEvent\Events\EventCommentPosted;
use App\Features\GroupTopic\TopicReadAccess;
use App\Listeners\GroupEvent\NotifyEventCommentPosted;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\GroupEvent\EventCommentedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ShapesAudience;
use Tests\TestCase;

class EventCommentNotificationRecipientsTest extends TestCase
{
    use RefreshDatabase;
    use ShapesAudience;

    private int $number = 0;

    private function comment(GroupEvent $event, Member $by): void
    {
        GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $by->getKey(), 'number' => ++$this->number]);
    }

    /** @return list<array{0: Member, 1: CommentReason}> */
    private function told(GroupEvent $event, Member $commenter): array
    {
        app(NotifyEventCommentPosted::class)->handle(new EventCommentPosted($event, $event->comments()->latest('id')->firstOrFail(), $commenter));

        return $this->toldInFeed(EventCommentedNotification::class);
    }

    public function test_the_event_author_is_told_of_a_reply_and_the_other_commenters_of_a_related_one_once_each(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $commenter = $this->joined($group);
        $other = $this->joined($group);
        $this->comment($event, $other);
        $this->comment($event, $other);
        $this->comment($event, $author);
        $this->comment($event, $commenter);

        $recipients = $this->told($event, $commenter);

        $this->assertSame(
            [[$author->getKey(), CommentReason::Reply], [$other->getKey(), CommentReason::Related]],
            $this->reasonsOf($recipients),
        );
    }

    public function test_the_author_commenting_on_their_own_event_tells_only_the_others(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $other = $this->joined($group);
        $this->comment($event, $other);

        $recipients = $this->told($event, $author);

        $this->assertSame([[$other->getKey(), CommentReason::Related]], $this->reasonsOf($recipients));
    }

    public function test_each_recipient_is_judged_as_of_now(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $left = Member::factory()->create();
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $left->getKey()]);
        $commenter = $this->joined($group);
        $member = $this->joined($group);
        $this->comment($event, $member);
        $gone = Member::factory()->create();
        $this->comment($event, $gone);
        $banned = $this->joined($group, $this->banned());
        $this->comment($event, $banned);
        $blocking = $this->joined($group);
        $this->block($blocking, $commenter);
        $this->comment($event, $blocking);
        $shunned = $this->joined($group);
        $this->comment($event, $shunned);
        $this->block($commenter, $shunned);

        $recipients = $this->told($event, $commenter);

        $this->assertSame([[$member->getKey(), CommentReason::Related]], $this->reasonsOf($recipients));
    }

    public function test_on_a_board_everyone_may_read_a_commenter_who_has_since_left_the_group_is_still_told(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        $author = $this->joined($group);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $commenter = $this->joined($group);
        $left = Member::factory()->create();
        $this->comment($event, $left);

        $recipients = $this->told($event, $commenter);

        $this->assertSame(
            [[$author->getKey(), CommentReason::Reply], [$left->getKey(), CommentReason::Related]],
            $this->reasonsOf($recipients),
        );
    }
}
