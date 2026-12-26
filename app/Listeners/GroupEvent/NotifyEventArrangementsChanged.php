<?php

namespace App\Listeners\GroupEvent;

use App\Features\GroupEvent\Events\EventArrangementsChanged;
use App\Jobs\BroadcastEventArrangementsChanged;

/** Queued because an event may have as many participants as its community has members. */
class NotifyEventArrangementsChanged
{
    public function handle(EventArrangementsChanged $event): void
    {
        BroadcastEventArrangementsChanged::dispatch(
            (int) $event->event->getKey(),
            (int) $event->editor->getKey(),
            $event->previous,
            now()->toImmutable(),
            $event->seated,
        );
    }
}
