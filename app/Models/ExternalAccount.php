<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\External\AccountWatch;
use App\Auth\External\Identity;
use App\Auth\External\Provider;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use SensitiveParameter;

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
 * @property string|null $refresh_token encrypted; what the provider is asked with (AccountWatch)
 * @property Carbon|null $asked_at when it was last asked, or the member last signed in with it; null while it is not asked
 * @property Carbon|null $stopped_at from when it was found stopped until the member signs in again
 */
#[Hidden(['refresh_token'])]
class ExternalAccount extends Model
{
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $fillable = ['member_id', 'issuer', 'issuer_hash', 'identity_hash', 'label', 'created_at', 'last_used_at', 'refresh_token', 'asked_at', 'stopped_at'];

    protected $casts = ['member_id' => 'integer', 'created_at' => 'datetime', 'last_used_at' => 'datetime', 'refresh_token' => 'encrypted', 'asked_at' => 'datetime', 'stopped_at' => 'datetime'];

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
        ] + self::asking($identity)) === 1;
    }

    public static function signedInWith(Identity $identity): void
    {
        static::where('identity_hash', $identity->key())->update(['last_used_at' => now()] + ($identity->provider->signsOutStopped
            // Google gives one at the first sign-in alone, and the one from then goes on being good.
            ? array_filter(self::asking($identity))
            : AccountWatch::NOTHING));
    }

    public static function sealed(#[SensitiveParameter] string $token): string
    {
        return Crypt::encryptString($token);
    }

    /** @return array{refresh_token: string|null, asked_at: Carbon|null} */
    private static function asking(Identity $identity): array
    {
        return [
            'refresh_token' => $identity->refreshToken === null ? null : self::sealed($identity->refreshToken),
            'asked_at' => $identity->provider->signsOutStopped ? now() : null,
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
