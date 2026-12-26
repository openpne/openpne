<?php

namespace App\Listeners\GroupEvent;

use App\Features\GroupEvent\Events\EventParticipationChanged;
use App\Listeners\Notifications\SendWebPushNudge;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\GroupEvent\EventPlaceGivenNotification;

class NotifyEventParticipationChanged
{
    public function __construct(private readonly SendWebPushNudge $push) {}

    public function handle(EventParticipationChanged $changed): void
    {
        if ($changed->fromWaitingList) {
            $changed->member->notify((new EventPlaceGivenNotification((int) $changed->event->getKey()))->locale($changed->member->locale ?? app()->getLocale()));
        }

        $organizer = $changed->event->member;
        if ($organizer === null) {
            return;
        }

        if ($changed->startedRow !== null) {
            $this->push->push($organizer, $changed->startedRow);
        }

        $notification = new EventParticipationNotification((int) $changed->event->getKey(), (int) $changed->member->getKey(), $changed->joined);
        if ($notification->isFor($organizer)) {
            $organizer->notify($notification->locale($organizer->locale ?? app()->getLocale()));
        }
    }
}
