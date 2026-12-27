<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A registered second factor and the mailed link that takes it back (docs/internals/security.md,
 * "Taking back a registration"). `token_hash` is SHA-256; the raw token exists only in the link.
 *
 * @property int $id
 * @property int $member_id
 * @property string $token_hash
 * @property int|null $passkey_id
 * @property int|null $mfa_setup_version the version the confirmed authenticator app left, when it is not a passkey
 * @property string|null $device what the user agent that registered it claimed
 * @property Carbon $created_at
 */
class SecondFactorUndo extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public const LIFETIME_DAYS = 7;

    public $timestamps = false;

    protected $fillable = ['member_id', 'token_hash', 'passkey_id', 'mfa_setup_version', 'device', 'created_at'];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer',
            'passkey_id' => 'integer',
            'mfa_setup_version' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public static function hash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    public function isExpired(): bool
    {
        return $this->created_at->lt(self::cutoff());
    }

    /** @return Builder<SecondFactorUndo> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', self::cutoff());
    }

    private static function cutoff(): Carbon
    {
        return now()->subDays(self::LIFETIME_DAYS);
    }
}
