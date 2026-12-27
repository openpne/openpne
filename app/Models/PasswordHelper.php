<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A member another one trusts to let them set a new password. Keyed by the pair, so a row is found with of().
 *
 * @property int $member_id
 * @property int $helper_id
 * @property Carbon|null $accepted_at null while the helper has not agreed
 * @property Carbon $created_at
 */
class PasswordHelper extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = ['member_id', 'helper_id', 'accepted_at', 'created_at'];

    protected $casts = ['member_id' => 'integer', 'helper_id' => 'integer', 'accepted_at' => 'datetime', 'created_at' => 'datetime'];

    /** @return Builder<PasswordHelper> */
    public static function of(int $memberId, int $helperId): Builder
    {
        return static::where('member_id', $memberId)->where('helper_id', $helperId);
    }

    /** Neither helps the other any more, as they are no longer friends. */
    public static function sever(int $aId, int $bId): void
    {
        static::of($aId, $bId)->delete();
        static::of($bId, $aId)->delete();
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function helper(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'helper_id');
    }
}
