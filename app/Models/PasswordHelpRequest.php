<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Someone who cannot sign in, asking from one browser for a new password with a helper's word.
 *
 * @property int $id
 * @property int $member_id
 * @property string $token_hash
 * @property string $digits what the person reads to their helper
 * @property string|null $device
 * @property Carbon $created_at
 * @property int|null $helper_id
 * @property Carbon|null $approved_at
 * @property Carbon|null $usable_at
 * @property Carbon|null $stopped_at
 * @property Carbon|null $used_at
 * @property Carbon|null $hold_ended_at
 */
class PasswordHelpRequest extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    /** Minutes the digits can be given to a helper. */
    public const ASK_MINUTES = 15;

    /** Hours a device still signed in has to stop an approved request. */
    public const WAIT_HOURS = 24;

    /** Hours the new password can be set once it may be. */
    public const USE_HOURS = 24;

    /** Days the ways into the account stay as they are after a helper's reset. */
    public const HOLD_DAYS = 7;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'member_id' => 'integer', 'helper_id' => 'integer', 'created_at' => 'datetime', 'approved_at' => 'datetime',
        'usable_at' => 'datetime', 'stopped_at' => 'datetime', 'used_at' => 'datetime', 'hold_ended_at' => 'datetime',
    ];

    public function helper(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'helper_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** Whether it was let through at once, as no device was signed in then: only such a one is usable from before it was approved. */
    public function skippedWait(): bool
    {
        return $this->usable_at !== null && $this->approved_at !== null && $this->usable_at->lt($this->approved_at);
    }

    /** @return 'asking'|'waiting'|'ready'|'stopped'|'over' */
    public function state(): string
    {
        return match (true) {
            $this->used_at !== null => 'over',
            $this->stopped_at !== null => 'stopped',
            $this->usable_at === null => $this->created_at->gt(now()->subMinutes(self::ASK_MINUTES)) ? 'asking' : 'over',
            $this->usable_at->isFuture() => 'waiting',
            default => $this->usable_at->gt(now()->subHours(self::USE_HOURS)) ? 'ready' : 'over',
        };
    }

    /**
     * Neither used nor stopped, and still of use to whoever asked.
     *
     * @param  Builder<PasswordHelpRequest>  $query
     * @return Builder<PasswordHelpRequest>
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->whereNull('stopped_at')->whereNull('used_at')->where('usable_at', '>', now()->subHours(self::USE_HOURS));
    }

    /**
     * @param  Builder<PasswordHelpRequest>  $query
     * @return Builder<PasswordHelpRequest>
     */
    public function scopeAsking(Builder $query): Builder
    {
        return $query->whereNull('stopped_at')->whereNull('approved_at')->where('created_at', '>', now()->subMinutes(self::ASK_MINUTES));
    }

    /**
     * After a helper's reset the ways into the account stay as they are, so that the member's own code still takes
     * it back from a helper who did it for themselves.
     *
     * @param  Builder<PasswordHelpRequest>  $query
     * @return Builder<PasswordHelpRequest>
     */
    public function scopeHolding(Builder $query): Builder
    {
        return $query->whereNull('hold_ended_at')->where('used_at', '>', now()->subDays(self::HOLD_DAYS));
    }

    public function holds(): bool
    {
        return $this->hold_ended_at === null && $this->used_at?->gt(now()->subDays(self::HOLD_DAYS)) === true;
    }

    /** @return Builder<PasswordHelpRequest> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::HOLD_DAYS + 3));
    }
}
