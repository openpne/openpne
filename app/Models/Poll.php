<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * `pollable_type` is a morph alias and is never written as a literal (docs/internals/polls.md).
 *
 * @property CarbonImmutable|null $closes_at
 * @property CarbonImmutable|null $closed_at
 */
#[Fillable(['pollable_type', 'pollable_id', 'question', 'is_multiple', 'shows_names', 'closes_at', 'closed_at'])]
class Poll extends Model
{
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return [
            'pollable_id' => 'integer',
            'is_multiple' => 'boolean',
            'shows_names' => 'boolean',
            'closes_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** @return MorphTo<Model, $this> the post it was made in */
    public function pollable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<PollOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(PollOption::class)->orderBy('number');
    }

    /** Read off the clock: nothing runs when the time comes, since a site may have no cron. */
    public function hasEnded(): bool
    {
        return $this->closed_at !== null || ($this->closes_at !== null && $this->closes_at->lessThanOrEqualTo(now()));
    }
}
