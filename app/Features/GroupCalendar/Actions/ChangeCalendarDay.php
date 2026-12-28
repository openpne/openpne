<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Changes one day of an entry that repeats: the day is taken out of it and stands as an entry of its own. */
class ChangeCalendarDay
{
    public function __construct(private readonly SkipCalendarDay $skip) {}

    /**
     * @param  CalendarEntryData|Closure(GroupCalendarEntry): CalendarEntryData  $data  the whole form, or, for a change of
     *                                                                                  a part of it, what makes the whole from that day as an entry of its own
     * @return GroupCalendarEntry|null the day's own entry, or the one that repeats where nothing was changed; null where somebody has deleted it
     *
     * @throws ValidationException
     */
    public function __invoke(Member $actor, GroupCalendarEntry $entry, Carbon $day, CalendarEntryData|Closure $data): ?GroupCalendarEntry
    {
        if (! GroupCalendarAccess::canChangeEntry($entry, $actor)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $entry, $day, $data): ?GroupCalendarEntry {
            $now = GroupCalendarEntry::query()->lockForUpdate()->find($entry->getKey());
            if ($now === null) {
                return null;
            }
            // Unlike a skip, a second one is refused: it would put the day there twice.
            if ($now->repeats === null || $now->daysWithin($day, $day) === []) {
                throw ValidationException::withMessages(['title' => $now->group_id === null ? __('This day is no longer among the repeats.') : __('This day is no longer among the repeats. Someone may have changed it.')]);
            }

            $own = $now->asOnceOn($day)->syncOriginal();
            $own->fill([...($data instanceof Closure ? $data($own) : $data)->columns(), 'repeats' => null, 'repeats_until' => null]);
            if (! $own->isDirty()) {
                return $now;
            }
            $left = ($this->skip)($actor, $now, $day);
            // With its last day the entry goes, and the message it was made from leads to what is left of it.
            $own->fill(['editor_id' => $actor->getKey(), 'group_message_id' => $left?->exists ? null : $now->group_message_id])->save();

            return $own;
        }, attempts: 3);
    }
}
