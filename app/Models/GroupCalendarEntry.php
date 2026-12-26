<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\CivilDate;
use App\Features\GroupCalendar\Repeat;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\GroupCalendarEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a group has on a day, short of an event that people are asked to (docs/internals/group-calendar.md).
 *
 * @property Carbon $start_date
 * @property Carbon $end_date the same day, or the last of several
 * @property Repeat|null $repeats the days above are then those of its first time
 * @property Carbon|null $repeats_until
 * @property list<string>|null $skipped_days
 */
#[Fillable(['member_id', 'editor_id', 'group_message_id', 'title', 'start_date', 'end_date', 'start_time', 'end_time', 'place', 'note', 'repeats', 'repeats_until', 'skipped_days'])]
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
            return $this->start_date->betweenIncluded($from, $to) ? [$this->start_date->format('Y-m-d')] : [];
        }
        $last = $this->repeats_until !== null && $this->repeats_until->lessThan($to) ? $this->repeats_until : $to;

        return array_values(array_diff($this->repeats->days($this->start_date, $from, $last), $this->skipped_days ?? []));
    }

    /** How many days after its first its last one is. */
    public function daysMore(): int
    {
        return (int) $this->start_date->diffInDays($this->end_date);
    }

    /** @return BelongsTo<Group, $this> */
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
