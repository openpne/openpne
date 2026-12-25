<?php

namespace App\Listeners\Group;

use App\Features\Group\Events\GroupJoined;
use App\Notifications\Group\JoinRequestApprovedNotification;

class NotifyJoinRequestApproved
{
    public function handle(GroupJoined $event): void
    {
        if ($event->approver === null) {
            return;
        }

        $event->member->notify(
            (new JoinRequestApprovedNotification($event->group, $event->approver))
                ->locale($event->member->locale ?? app()->getLocale()),
        );
    }
}
