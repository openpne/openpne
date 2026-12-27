<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\CivilDate;
use App\Features\GroupCalendar\EntryColor;
use App\Features\GroupCalendar\Repeat;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\GroupCalendarEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a group has on a day, short of an event that people are asked to, or what one member has and nobody else
 * sees (docs/internals/group-calendar.md).
 *
 * @property int|null $group_id null where it is a member's own
 * @property int|null $owner_id whose own it is, null where it is a group's
 * @property Carbon $start_date
 * @property Carbon $end_date the same day, or the last of several
 * @property Repeat|null $repeats the days above are then those of its first time
 * @property Carbon|null $repeats_until
 * @property list<string>|null $skipped_days
 * @property EntryColor|null $color null is the group's, or for a member's own a gray
 */
#[Fillable(['group_id', 'member_id', 'owner_id', 'editor_id', 'group_message_id', 'title', 'start_date', 'end_date', 'start_time', 'end_time', 'place', 'note', 'repeats', 'repeats_until', 'skipped_days', 'color'])]
class GroupCalendarEntry extends Model
{
    /** @use HasFactory<GroupCalendarEntryFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    /** The longest run of days, which is how far before a day the entries that reach it can begin. */
    public const MAX_DAYS = 366;

    protected function casts(): array
    {
        return [
            'start_date' => CivilDate::class,
            'end_date' => CivilDate::class,
            'repeats' => Repeat::class,
            'repeats_until' => CivilDate::class,
            'skipped_days' => 'array',
            'color' => EntryColor::class,
        ];
    }

    /**
     * The days it begins on, from $from to $to with both counted in.
     *
     * @return list<string> Y-m-d
     */
    public function daysWithin(Carbon $from, Carbon $to): array
    {
        if ($this->repeats === null) {
            $day = $this->start_date->format('Y-m-d');

            return $day >= $from->format('Y-m-d') && $day <= $to->format('Y-m-d') ? [$day] : [];
        }
        $last = $this->repeats_until !== null && $this->repeats_until->lessThan($to) ? $this->repeats_until : $to;

        return array_values(array_diff($this->repeats->days($this->start_date, $from, $last), $this->skipped_days ?? []));
    }

    /** How many days after its first its last one is. */
    public function daysMore(): int
    {
        // Rounded: a day on which the clock is put forward at midnight begins at 01:00.
        return (int) round($this->start_date->diffInDays($this->end_date));
    }

    /** The first day it stands on that is not skipped, or null where none is left. */
    public function firstDay(): ?string
    {
        $skipped = count($this->skipped_days ?? []);

        // One day more than were skipped.
        return $skipped === 0 ? $this->start_date->format('Y-m-d') : ($this->daysWithin($this->start_date, $this->start_date->copy()->addDays($this->daysOf($skipped)))[0] ?? null);
    }

    /** The day to open it on: of those it begins on, the one under way or next, or the last once all are gone by. */
    public function nearestDay(Carbon $today): string
    {
        if ($this->repeats === null) {
            return $this->start_date->format('Y-m-d');
        }
        // One day more than were skipped, as in firstDay().
        $days = $this->daysOf(count($this->skipped_days ?? []) + 1);
        $from = $this->start_date->max($today->copy()->subDays($this->daysMore()));
        $last = $this->repeats_until;

        return $this->daysWithin($from, $from->copy()->addDays($days))[0]
            ?? ($last === null ? null : array_last($this->daysWithin($last->copy()->subDays($days), $last)))
            ?? $this->start_date->format('Y-m-d');
    }

    /** Days in which it begins that many times more, whichever day is counted from. */
    public function daysOf(int $times): int
    {
        return $times * ($this->repeats?->furthest() ?? 0);
    }

    /** After a change of its days. The first day is where somebody has just put it, so that one is back. */
    public function keepSkippedDaysItStillComesTo(): void
    {
        $kept = array_values(array_filter($this->skipped_days ?? [], fn (string $day): bool => $day !== $this->start_date->format('Y-m-d')
            && $this->repeats?->days($this->start_date, Carbon::parse($day), Carbon::parse($day)) === [$day]));
        $this->skipped_days = $kept === [] ? null : $kept;
    }

    /** One of its days as an entry that does not repeat, not saved. */
    public function asOnceOn(Carbon $day): self
    {
        return $this->replicate(['group_message_id'])->fill([
            'start_date' => $day->format('Y-m-d'),
            'end_date' => $day->copy()->addDays($this->daysMore())->format('Y-m-d'),
            'repeats' => null,
            'repeats_until' => null,
            'skipped_days' => null,
        ]);
    }

    /** @return BelongsTo<Group, $this> none where it is a member's own */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Member, $this> who wrote it, or null once they have withdrawn */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Member, $this> who changed it last, or null where nobody has or they have withdrawn */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'editor_id');
    }
}
