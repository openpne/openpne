<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;

class CreateCalendarEntry
{
    public function __invoke(Member $author, Group $group, CalendarEntryData $data): GroupCalendarEntry
    {
        if (! GroupCalendarAccess::canWrite($group, $author)) {
            throw new AuthorizationException;
        }

        return $group->calendarEntries()->create(['member_id' => $author->getKey(), ...$data->columns()]);
    }
}
