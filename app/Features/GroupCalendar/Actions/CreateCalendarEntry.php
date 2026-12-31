<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class CreateCalendarEntry
{
    /** @param  Group|null  $group  null for an entry that is the author's own */
    public function __invoke(Member $author, ?Group $group, CalendarEntryData $data): GroupCalendarEntry
    {
        if (! ($group === null ? GroupCalendarAccess::canKeepOwn($author) : GroupCalendarAccess::canWrite($group, $author))) {
            throw new AuthorizationException;
        }

        return DB::transaction(static fn (): GroupCalendarEntry => GroupCalendarEntry::query()->create([
            'group_id' => $group?->getKey(),
            'owner_id' => $group === null ? $author->getKey() : null,
            'member_id' => $author->getKey(),
            ...$data->columns(),
        ]));
    }
}
