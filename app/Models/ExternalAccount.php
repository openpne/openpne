<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\External\Identity;
use App\Auth\External\Provider;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An account at an identity provider that signs a member in, one of each provider.
 *
 * @property int $id
 * @property int $member_id
 * @property string $issuer
 * @property string $issuer_hash
 * @property string $identity_hash Identity::key()
 * @property string|null $label what the member knows the account by, as it was when they connected it
 * @property Carbon $created_at
 * @property Carbon|null $last_used_at
 */
class ExternalAccount extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $fillable = ['member_id', 'issuer', 'issuer_hash', 'identity_hash', 'label', 'created_at', 'last_used_at'];

    protected $casts = ['member_id' => 'integer', 'created_at' => 'datetime', 'last_used_at' => 'datetime'];

    /** @return Builder<ExternalAccount> */
    public static function of(int $memberId, Provider $provider): Builder
    {
        return static::where('member_id', $memberId)->where('issuer_hash', hash('sha256', $provider->issuer));
    }

    public static function holding(Identity $identity): ?self
    {
        return static::where('identity_hash', $identity->key())->first();
    }

    /** False where the account, or this member's place for one of the provider, is taken. */
    public static function connect(int $memberId, Identity $identity): bool
    {
        return static::insertOrIgnore([
            'member_id' => $memberId,
            'issuer' => $identity->provider->issuer,
            'issuer_hash' => hash('sha256', $identity->provider->issuer),
            'identity_hash' => $identity->key(),
            'label' => $identity->label,
            'created_at' => now(),
        ]) === 1;
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
