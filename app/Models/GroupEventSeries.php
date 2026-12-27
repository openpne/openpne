<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One occasion held again every year. It has no name of its own: the events in it say what it is. */
#[Fillable(['group_id'])]
class GroupEventSeries extends Model
{
    use StoresTimesInUtc;

    protected $table = 'group_event_series';

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return HasMany<GroupEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(GroupEvent::class);
    }
}
