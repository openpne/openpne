<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A job or a time of an event, with a capacity of its own (docs/internals/group-boards.md, "Slots of an event"). */
#[Fillable(['group_event_id', 'name', 'capacity', 'position'])]
class GroupEventSlot extends Model
{
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['capacity' => 'integer', 'position' => 'integer'];
    }

    /** @return BelongsTo<GroupEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(GroupEvent::class, 'group_event_id');
    }

    /** @return HasMany<GroupEventMember, $this> */
    public function eventMembers(): HasMany
    {
        return $this->hasMany(GroupEventMember::class);
    }

    /** @return HasMany<GroupEventNonMember, $this> */
    public function nonMembers(): HasMany
    {
        return $this->hasMany(GroupEventNonMember::class);
    }

    /** Everybody who takes part in it, with an account or without. */
    public function participantCount(): int
    {
        return $this->eventMembers()->count() + $this->nonMembers()->count();
    }
}
