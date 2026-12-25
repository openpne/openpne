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

        // Saved unchanged, it goes on naming who really changed it.
        if ($entry->fill($data->columns())->isDirty()) {
            $entry->fill(['editor_id' => $actor->getKey()])->save();
        }
    }
}
