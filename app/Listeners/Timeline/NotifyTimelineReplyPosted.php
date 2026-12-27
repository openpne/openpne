<?php

namespace App\Listeners\Timeline;

use App\Features\Timeline\Events\TimelineReplyPosted;
use App\Features\Timeline\Queries\TimelineReplyNotificationRecipients;
use App\Jobs\BroadcastCommentToCoCommenters;
use App\Notifications\CommentReason;
use App\Notifications\Timeline\TimelineRepliedNotification;

/** The event's mention snapshot is subtracted from the audience, so a member the reply named hears about it once. */
class NotifyTimelineReplyPosted
{
    public function __construct(private readonly TimelineReplyNotificationRecipients $recipients) {}

    public function handle(TimelineReplyPosted $event): void
    {
        $owner = $this->recipients->owner($event->reply, $event->author, $event->mentionedMemberIds);
        $owner?->notify(
            (new TimelineRepliedNotification($event->author, $event->reply, CommentReason::Reply))
                ->locale($owner->locale ?? app()->getLocale()),
        );

        $others = $this->recipients->coReplierIds($event->reply, $event->author, $event->mentionedMemberIds);
        if ($others !== []) {
            BroadcastCommentToCoCommenters::dispatch(new TimelineRepliedNotification($event->author, $event->reply, CommentReason::Related), $others);
        }
    }
}
