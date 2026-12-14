<?php

declare(strict_types=1);

namespace App\Listeners\Reactions;

use App\Features\Reactions\Events\ReactionAdded;
use App\Features\Reactions\Notifications\ReactedContent;
use App\Models\Member;

/** Only what spares a job is checked here; every condition is decided when the row is written. */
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

        $recipient->notify(
            (new ($content->notification)($event->reactionId, $event->reactableType, $event->reactableId, $event->reactorId))
                ->locale($recipient->locale ?? app()->getLocale()),
        );
    }
}
