<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Takes one day out of an entry that repeats. */
class SkipCalendarDay
{
    /**
     * A day it does not stand on is left at that: a second press, or another member's, is no error. So is an entry
     * that no longer repeats, whose day is not one of several.
     *
     * @return GroupCalendarEntry|null as it now stands, gone (`exists`) where this was its last day; null where it was gone before
     */
    public function __invoke(Member $actor, GroupCalendarEntry $entry, Carbon $day): ?GroupCalendarEntry
    {
        if (! GroupCalendarAccess::canWrite($entry->group, $actor)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $entry, $day): ?GroupCalendarEntry {
            // Two members skipping two days at once would otherwise keep one.
            $now = GroupCalendarEntry::query()->lockForUpdate()->find($entry->getKey());
            if ($now?->repeats === null || $now->daysWithin($day, $day) === []) {
                return $now;
            }
            $now->fill(['skipped_days' => [...$now->skipped_days ?? [], $day->format('Y-m-d')], 'editor_id' => $actor->getKey()]);
            // With no day left nobody could reach it to delete it.
            $now->firstDay() === null ? $now->delete() : $now->save();

            return $now;
        }, attempts: 3);
    }
}
