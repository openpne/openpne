<?php

declare(strict_types=1);

namespace App\Models;

use App\Features\AiAccount\Calls\CallAct;
use App\Features\AiAccount\Calls\CallPlace;
use App\Features\AiAccount\Calls\HeldCall;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * That an AI account was addressed, and where; never what was written (docs/internals/ai-calls.md).
 *
 * @property int $id
 * @property int $member_id the AI account
 * @property int|null $caller_id
 * @property CallAct $act
 * @property CallPlace $place
 * @property int $place_id
 * @property int|null $group_id
 * @property int|null $comment_id
 * @property int|null $poll_id
 * @property int $chain how many calls by AI accounts led to it, itself included; 0 for a person's
 * @property HeldCall|null $held
 * @property Carbon $created_at
 */
class AiCall extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public const UPDATED_AT = null;

    public const KEPT_DAYS = 30;

    protected $fillable = ['member_id', 'caller_id', 'act', 'place', 'place_id', 'group_id', 'comment_id', 'poll_id', 'chain', 'held'];

    protected $attributes = ['act' => 'wrote'];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer', 'caller_id' => 'integer', 'place_id' => 'integer', 'group_id' => 'integer', 'comment_id' => 'integer', 'poll_id' => 'integer', 'chain' => 'integer',
            'act' => CallAct::class, 'place' => CallPlace::class, 'held' => HeldCall::class,
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function caller(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'caller_id');
    }

    /** @return HasMany<AiCallDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(AiCallDelivery::class);
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::KEPT_DAYS));
    }
}
