<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\Diary\DiaryCommentedNotification;
use App\Notifications\GroupEvent\EventCommentBroadcastNotification;
use App\Notifications\GroupEvent\EventCommentedNotification;
use App\Notifications\GroupTopic\TopicCommentBroadcastNotification;
use App\Notifications\GroupTopic\TopicCommentedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The mail of a comment opens where the notification of it does: at the comment, on the page it is on. */
class CommentMailAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_mail_opens_at_its_comment(): void
    {
        [$writer, $reader] = Member::factory()->count(2)->create()->all();
        $group = Group::factory()->create();
        $diary = Diary::factory()->create();
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey()]);

        $first = [];
        foreach ([[DiaryComment::class, 'diary_id', $diary], [GroupTopicComment::class, 'group_topic_id', $topic], [GroupEventComment::class, 'group_event_id', $event]] as [$class, $key, $host]) {
            foreach (range(1, 21) as $number) {
                $comment = $class::factory()->create([$key => $host->getKey(), 'member_id' => $writer->getKey(), 'number' => $number]);
                $first[$class] ??= $comment;
            }
        }
        $onDiary = $first[DiaryComment::class];
        $onTopic = $first[GroupTopicComment::class];
        $onEvent = $first[GroupEventComment::class];

        foreach ([
            [new DiaryCommentedNotification($writer, $diary, $onDiary, CommentReason::Reply), "/diary/{$diary->id}?page=2#comment-{$onDiary->id}"],
            [new TopicCommentedNotification($writer, $topic, $onTopic, CommentReason::Reply), "/topics/{$topic->id}?page=2#comment-{$onTopic->id}"],
            [new TopicCommentBroadcastNotification($group, $topic, $onTopic, $writer, ['mail']), "/topics/{$topic->id}?page=2#comment-{$onTopic->id}"],
            [new EventCommentedNotification($writer, $event, $onEvent, CommentReason::Reply), "/events/{$event->id}?page=2#comment-{$onEvent->id}"],
            [new EventCommentBroadcastNotification($group, $event, $onEvent, $writer, ['mail']), "/events/{$event->id}?page=2#comment-{$onEvent->id}"],
        ] as [$notification, $address]) {
            $this->assertStringContainsString(url($address), $this->renderMailText($notification->toMail($reader)), $notification::class);
        }
    }
}
