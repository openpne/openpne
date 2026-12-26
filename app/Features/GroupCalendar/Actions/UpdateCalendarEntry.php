<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class UpdateCalendarEntry
{
    /**
     * @param  CalendarEntryData|Closure(GroupCalendarEntry): CalendarEntryData  $data  the whole form, or, for a change of
     *                                                                                  a part of it, what makes the whole from the entry as it is under the lock
     * @return GroupCalendarEntry|null as it now stands, or null where somebody has deleted it
     */
    public function __invoke(Member $actor, GroupCalendarEntry $entry, CalendarEntryData|Closure $data): ?GroupCalendarEntry
    {
        if (! GroupCalendarAccess::canWrite($entry->group, $actor)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $entry, $data): ?GroupCalendarEntry {
            // A day that somebody skips at this moment would otherwise outlive the rhythm it was a day of.
            $now = GroupCalendarEntry::query()->lockForUpdate()->find($entry->getKey());
            if ($now === null) {
                return null;
            }
            $now->fill(($data instanceof Closure ? $data($now) : $data)->columns());
            // The days left out were days of the old rhythm.
            if ($now->isDirty(['start_date', 'repeats'])) {
                $now->skipped_days = null;
            }
            // Saved unchanged, it goes on naming who really changed it.
            if ($now->isDirty()) {
                $now->fill(['editor_id' => $actor->getKey()])->save();
            }

            return $now;
        });
    }
}
