<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;

class UpdateCalendarEntry
{
    public function __invoke(Member $actor, GroupCalendarEntry $entry, CalendarEntryData $data): void
    {
        if (! GroupCalendarAccess::canWrite($entry->group, $actor)) {
            throw new AuthorizationException;
        }

        $entry->fill($data->columns());
        // The days left out were days of the old rhythm.
        if ($entry->isDirty(['start_date', 'repeats'])) {
            $entry->skipped_days = null;
        }
        // Saved unchanged, it goes on naming who really changed it.
        if ($entry->isDirty()) {
            $entry->fill(['editor_id' => $actor->getKey()])->save();
        }
    }
}
