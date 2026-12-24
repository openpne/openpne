<?php

namespace App\Listeners\Diary;

use App\Features\Diary\Events\DiaryCommentPosted;
use App\Features\Diary\Queries\DiaryCommentNotificationRecipients;
use App\Jobs\BroadcastCommentToCoCommenters;
use App\Notifications\CommentReason;
use App\Notifications\Diary\DiaryCommentedNotification;

class NotifyDiaryCommentPosted
{
    public function __construct(private readonly DiaryCommentNotificationRecipients $recipients) {}

    public function handle(DiaryCommentPosted $event): void
    {
        $owner = $this->recipients->owner($event->diary, $event->commenter);
        $owner?->notify(
            (new DiaryCommentedNotification($event->commenter, $event->diary, $event->comment, CommentReason::Reply))
                ->locale($owner->locale ?? app()->getLocale()),
        );

        $others = $this->recipients->coCommenterIds($event->diary, $event->commenter);
        if ($others !== []) {
            BroadcastCommentToCoCommenters::dispatch(new DiaryCommentedNotification($event->commenter, $event->diary, $event->comment, CommentReason::Related), $others);
        }
    }
}
