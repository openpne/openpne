<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class DeleteCalendarEntry
{
    /** @return GroupCalendarEntry|null as it was when it went, or null where it was gone before */
    public function __invoke(Member $actor, GroupCalendarEntry $entry): ?GroupCalendarEntry
    {
        if (! GroupCalendarAccess::canWrite($entry->group, $actor)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($entry): ?GroupCalendarEntry {
            $now = GroupCalendarEntry::query()->lockForUpdate()->find($entry->getKey());
            $now?->delete();

            return $now;
        });
    }
}
