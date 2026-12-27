<?php

namespace App\Models;

use App\Features\Auth\RegistrationTokenSource;
use App\Models\Concerns\StoresTimesInUtc;
use App\Rules\NewLoginId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * `token` holds a SHA-256 hash; the raw token exists only in the emailed link.
 *
 * @property int $id
 * @property string $email
 * @property string $token
 * @property RegistrationTokenSource $source
 * @property int|null $inviter_id
 * @property int|null $invite_link_id
 * @property Carbon|null $created_at
 */
class RegistrationToken extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $fillable = ['email', 'token', 'source', 'inviter_id', 'invite_link_id', 'created_at'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'source' => RegistrationTokenSource::class,
        ];
    }

    /** The member who issued a member invite or made the invite link, or null for self/admin issuance (or a deleted inviter). */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'inviter_id');
    }

    /** Whether `email` holds a login ID, as the operator's invitation of an administrator may. */
    public function namesLoginId(): bool
    {
        return NewLoginId::accepts($this->email);
    }

    /** Whether a member already signs in with what the link is for. */
    public function claimed(): bool
    {
        return $this->namesLoginId()
            ? Member::where('login_id', $this->email)->exists()
            : Member::whereRaw('lower(email) = ?', [$this->email])->exists();
    }

    /** Whether the link is still within its lifetime; whether it is still the address's current link is the caller's to check. */
    public function isLive(): bool
    {
        return $this->created_at !== null
            && $this->created_at->gt(now()->subMinutes((int) config('openpne.registration.token_ttl_minutes')));
    }

    /**
     * @param  Builder<RegistrationToken>  $query
     * @return Builder<RegistrationToken>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('created_at', '>', now()->subMinutes((int) config('openpne.registration.token_ttl_minutes')));
    }

    /**
     * @return Builder<RegistrationToken>
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subMinutes((int) config('openpne.registration.token_ttl_minutes')));
    }
}
