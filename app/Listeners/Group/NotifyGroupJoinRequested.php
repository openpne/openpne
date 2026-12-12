<?php

namespace App\Listeners\Group;

use App\Features\Group\Events\GroupJoinRequested;
use App\Features\Group\Queries\GroupJoinNotificationRecipients;
use App\Notifications\Group\GroupJoinRequestedNotification;

class NotifyGroupJoinRequested
{
    public function __construct(private readonly GroupJoinNotificationRecipients $recipients) {}

    public function handle(GroupJoinRequested $event): void
    {
        foreach ($this->recipients->admins($event->group, $event->member) as $admin) {
            $admin->notify(
                (new GroupJoinRequestedNotification($event->group, $event->member))
                    ->locale($admin->locale ?? app()->getLocale()),
            );
        }
    }
}
