<?php

declare(strict_types=1);

namespace App\Listeners\GroupTodo;

use App\Features\GroupTodo\Events\PutInCharge;
use App\Models\Member;
use App\Notifications\GroupTodo\PutInChargeNotification;

class NotifyPutInCharge
{
    public function handle(PutInCharge $event): void
    {
        $member = Member::find($event->memberId);

        $member?->notify((new PutInChargeNotification($event->todoIds, $event->groupId, (int) $event->by->getKey()))->locale($member->locale ?? app()->getLocale()));
    }
}
