<?php

namespace App\Listeners\GroupTopic;

use App\Features\GroupTopic\Events\TopicCommentPosted;
use App\Features\GroupTopic\Queries\TopicCommentNotificationRecipients;
use App\Jobs\BroadcastCommentToCoCommenters;
use App\Jobs\BroadcastTopicCommentPosted;
use App\Notifications\CommentReason;
use App\Notifications\GroupTopic\TopicCommentedNotification;

class NotifyTopicCommentPosted
{
    public function __construct(private readonly TopicCommentNotificationRecipients $recipients) {}

    public function handle(TopicCommentPosted $event): void
    {
        $author = $this->recipients->author($event->topic, $event->commenter);
        $author?->notify(
            (new TopicCommentedNotification($event->commenter, $event->topic, $event->comment, CommentReason::Reply))
                ->locale($author->locale ?? app()->getLocale()),
        );

        $others = $this->recipients->coCommenterIds($event->topic, $event->commenter);
        if ($others !== []) {
            BroadcastCommentToCoCommenters::dispatch(new TopicCommentedNotification($event->commenter, $event->topic, $event->comment, CommentReason::Related), $others);
        }

        // The excluded ids are snapshotted now, never re-derived when the job runs
        // (docs/internals/notifications.md, "Broadcast fan-out").
        BroadcastTopicCommentPosted::dispatch(
            (int) $event->topic->getKey(),
            (int) $event->comment->getKey(),
            (int) $event->commenter->getKey(),
            [...$others, (int) $event->commenter->getKey(), ...($event->topic->member_id === null ? [] : [(int) $event->topic->member_id])],
        );
    }
}
