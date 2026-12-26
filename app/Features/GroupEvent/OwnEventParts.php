<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Models\Member;
use Illuminate\Database\Eloquent\Collection;

/** Which events of a list the viewer takes part in or waits for, for the list to mark them. */
final class OwnEventParts
{
    /**
     * Callers' events carry open_date, group_id and capacity.
     *
     * @param  iterable<GroupEvent>  $events
     * @return array<int, 'in'|'waiting'> by the event's id; one the viewer has no part in is left out
     */
    public static function of(Member $viewer, iterable $events): array
    {
        $events = Collection::make($events);
        if ($events->isEmpty()) {
            return [];
        }
        $in = GroupEventMember::query()->where('member_id', $viewer->getKey())->whereIntegerInRaw('group_event_id', $events->modelKeys())->pluck('group_event_id')->all();
        // Once an event is over, no place opens in it any more.
        $waiting = EventWaitingList::waitedForBy($viewer, $events->reject(static fn (GroupEvent $event): bool => $event->isClosed()));

        return array_fill_keys($in, 'in') + array_fill_keys($waiting, 'waiting');
    }
}
