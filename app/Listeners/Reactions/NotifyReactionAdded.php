<?php

declare(strict_types=1);

namespace App\Listeners\Reactions;

use App\Features\Reactions\Events\ReactionAdded;
use App\Features\Reactions\Notifications\ReactedContent;
use App\Features\Reactions\Notifications\ReactionNotificationChannel;
use App\Models\Member;

class NotifyReactionAdded
{
    public function handle(ReactionAdded $event): void
    {
        $content = ReactedContent::find($event->reactableType, $event->reactableId);
        if ($content === null || $content->authorId === null || $content->authorId === $event->reactorId) {
            return;
        }

        $recipient = Member::find($content->authorId);
        if ($recipient === null) {
            return;
        }

        $notification = new ($content->notification)($event->reactionId, $event->reactableType, $event->reactableId, $event->reactorId);
        if (ReactionNotificationChannel::deliverable($recipient, $notification) === null) {
            return;
        }

        $recipient->notify($notification->locale($recipient->locale ?? app()->getLocale()));
    }
}
