<?php

namespace App\Listeners\GroupEvent;

use App\Features\GroupEvent\Events\EventCommentPosted;
use App\Features\GroupEvent\Queries\EventCommentNotificationRecipients;
use App\Jobs\BroadcastCommentToCoCommenters;
use App\Jobs\BroadcastEventCommentPosted;
use App\Notifications\CommentReason;
use App\Notifications\GroupEvent\EventCommentedNotification;

class NotifyEventCommentPosted
{
    public function __construct(private readonly EventCommentNotificationRecipients $recipients) {}

    public function handle(EventCommentPosted $event): void
    {
        $author = $this->recipients->author($event->event, $event->commenter);
        $author?->notify(
            (new EventCommentedNotification($event->commenter, $event->event, $event->comment, CommentReason::Reply))
                ->locale($author->locale ?? app()->getLocale()),
        );

        $others = $this->recipients->coCommenterIds($event->event, $event->commenter);
        if ($others !== []) {
            BroadcastCommentToCoCommenters::dispatch(new EventCommentedNotification($event->commenter, $event->event, $event->comment, CommentReason::Related), $others);
        }

        // The excluded ids are snapshotted now, never re-derived when the job runs
        // (docs/internals/notifications.md, "Broadcast fan-out").
        BroadcastEventCommentPosted::dispatch(
            (int) $event->event->getKey(),
            (int) $event->comment->getKey(),
            (int) $event->commenter->getKey(),
            [...$others, (int) $event->commenter->getKey(), ...($event->event->member_id === null ? [] : [(int) $event->event->member_id])],
        );
    }
}
