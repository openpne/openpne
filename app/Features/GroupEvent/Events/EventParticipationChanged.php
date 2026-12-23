<?php

namespace App\Features\GroupEvent\Events;

use App\Models\GroupEvent;
use App\Models\Member;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Notifications\DatabaseNotification;

/** Not fired for an RSVP that comes with a comment: the comment is what tells of that one. */
class EventParticipationChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly GroupEvent $event,
        public readonly Member $member,
        public readonly bool $joined,
        /** The feed row of the event's author, when this change started one. */
        public readonly ?DatabaseNotification $startedRow,
    ) {}
}
