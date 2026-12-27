<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * `token` and `cancel_token` hold SHA-256 hashes; the raw tokens exist only in the confirmation and
 * cancel links. One row per member, cascading away with the member.
 *
 * @property int $id
 * @property int $member_id
 * @property int $member_session_generation
 * @property string $new_email
 * @property string $token
 * @property string|null $cancel_token
 * @property Carbon|null $created_at
 */
class EmailChangeRequest extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $fillable = ['member_id', 'member_session_generation', 'new_email', 'token', 'cancel_token', 'created_at'];

    protected function casts(): array
    {
        return [
            'member_session_generation' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * Within its TTL and at the session generation it was requested at, since a revocation raises that and leaves the row
     * (docs/internals/sessions.md, "Revocation"). An answer that changes the member takes `$member` from a read under its lock.
     */
    public function isLiveFor(Member $member): bool
    {
        return (int) $member->getKey() === (int) $this->member_id
            && $this->member_session_generation === (int) $member->session_generation
            && $this->created_at?->gt(now()->subMinutes((int) config('openpne.email_change.token_ttl_minutes'))) === true;
    }

    /**
     * @return Builder<EmailChangeRequest>
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subMinutes((int) config('openpne.email_change.token_ttl_minutes')));
    }
}
