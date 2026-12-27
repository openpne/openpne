<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One drawing of the consent screen for one authorization request (docs/internals/mcp.md, "Signing in from a client").
 * `login_key`, `digest` and `token_digest` hold keyed digests, never the values themselves.
 *
 * @property string $id
 * @property int $member_id
 * @property string $login_key
 * @property string $digest
 * @property string $token_digest
 * @property int $expires_at Unix seconds
 * @property int|null $ended_at Unix seconds
 * @property string|null $outcome
 */
class OAuthConsentRequest extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    protected $table = 'oauth_consent_requests';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['id', 'member_id', 'login_key', 'digest', 'token_digest', 'expires_at', 'ended_at', 'outcome'];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'expires_at' => 'integer',
            'ended_at' => 'integer',
        ];
    }

    /** @return Builder<OAuthConsentRequest> */
    public function prunable(): Builder
    {
        return static::where('expires_at', '<=', now()->getTimestamp());
    }
}
