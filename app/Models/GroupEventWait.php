<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A member on the waiting list of a full event; the ids are the order. Read it through EventWaitingList. */
#[Fillable(['group_event_id', 'member_id', 'group_event_slot_id'])]
class GroupEventWait extends Model
{
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['group_event_slot_id' => 'integer'];
    }

    /** @return BelongsTo<GroupEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(GroupEvent::class, 'group_event_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
