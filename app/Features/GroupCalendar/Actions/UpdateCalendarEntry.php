<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class UpdateCalendarEntry
{
    public function __invoke(Member $actor, GroupCalendarEntry $entry, CalendarEntryData $data): void
    {
        if (! GroupCalendarAccess::canWrite($entry->group, $actor)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($actor, $entry, $data): void {
            // A day that somebody skips at this moment would otherwise outlive the rhythm it was a day of.
            $now = GroupCalendarEntry::query()->lockForUpdate()->find($entry->getKey());
            if ($now === null) {
                return;
            }
            $now->fill($data->columns());
            // The days left out were days of the old rhythm.
            if ($now->isDirty(['start_date', 'repeats'])) {
                $now->skipped_days = null;
            }
            // Saved unchanged, it goes on naming who really changed it.
            if ($now->isDirty()) {
                $now->fill(['editor_id' => $actor->getKey()])->save();
            }
        });
    }
}
