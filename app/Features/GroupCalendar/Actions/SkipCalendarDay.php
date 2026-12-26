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
    /** A day it does not stand on is left at that: a second press, or another member's, is no error. */
    public function __invoke(Member $actor, GroupCalendarEntry $entry, Carbon $day): void
    {
        if (! GroupCalendarAccess::canWrite($entry->group, $actor)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($actor, $entry, $day): void {
            // Two members skipping two days at once would otherwise keep one.
            $now = GroupCalendarEntry::query()->lockForUpdate()->find($entry->getKey());
            if ($now === null || $now->daysWithin($day, $day) === []) {
                return;
            }
            $now->fill(['skipped_days' => [...$now->skipped_days ?? [], $day->format('Y-m-d')], 'editor_id' => $actor->getKey()]);
            // With no day left nobody could reach it to delete it.
            $now->firstDay() === null ? $now->delete() : $now->save();
        });
    }
}
