<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One identity check, good for one operation of one purpose by one login (docs/internals/security.md,
 * "Grants"). `subject`, `factors` and `login_key` hold keyed digests, never the values themselves.
 *
 * @property string $id
 * @property int $member_id
 * @property string $purpose
 * @property string|null $subject
 * @property string $factors
 * @property string $login_key
 * @property int $expires_at Unix seconds
 * @property int|null $used_at Unix seconds
 * @property int|null $revoked_at Unix seconds
 */
class ReauthGrant extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['id', 'member_id', 'purpose', 'subject', 'factors', 'login_key', 'expires_at', 'used_at', 'revoked_at'];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'expires_at' => 'integer',
            'used_at' => 'integer',
            'revoked_at' => 'integer',
        ];
    }

    /** @return Builder<ReauthGrant> */
    public function prunable(): Builder
    {
        return static::where('expires_at', '<=', now()->getTimestamp());
    }
}
