<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Somebody without an account whom the organizer signed up by name. Read the names through EventNonMembers. */
#[Fillable(['group_event_id', 'group_event_slot_id', 'name'])]
class GroupEventNonMember extends Model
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
}
