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
 * Someone who cannot sign in asking for a new password from one browser.
 *
 * @property int $id
 * @property int|null $member_id
 * @property string $token_hash
 * @property string $digits what the person reads to their helper
 * @property string|null $device
 * @property Carbon $created_at
 * @property int|null $helper_id
 * @property bool $by_operator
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

    /** Hours a signed-in device has to stop an approved request. */
    public const WAIT_HOURS = 24;

    /** Hours the new password can be set once it may be. */
    public const USE_HOURS = 24;

    /** Days the ways into the account stay as they are after a helper's reset. */
    public const HOLD_DAYS = 7;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'member_id' => 'integer', 'helper_id' => 'integer', 'by_operator' => 'boolean', 'created_at' => 'datetime', 'approved_at' => 'datetime',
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

    /** @return Builder<PasswordHelpRequest> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(30));
    }
}
