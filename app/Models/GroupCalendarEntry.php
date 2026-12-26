<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\CivilDate;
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
 */
#[Fillable(['member_id', 'editor_id', 'group_message_id', 'title', 'start_date', 'end_date', 'start_time', 'end_time', 'place', 'note'])]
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
        ];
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
