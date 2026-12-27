<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use App\Support\SiteMail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A link a member hands out themselves. Opening it only asks for an address, to which a registration link is
 * mailed (docs/internals/security.md, "Invite links").
 *
 * @property int $id
 * @property int $member_id
 * @property string $token
 * @property int|null $max_uses how many may register through it; null for no limit
 * @property int $uses how many have
 * @property bool $without_email registers whoever opens it with a login ID instead of an address
 * @property bool $offers_help its maker offers to help the person they invite set a new password
 * @property Carbon $expires_at
 * @property Carbon $created_at
 */
class InviteLink extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    /** Days a link may be made to last, the default first. */
    public const DAYS = [7, 1, 30];

    /** How many people a link may be made to let in, the default first. */
    public const MAX_USES = [null, 1, 10, 50];

    /** The same for a link that registers whoever opens it, no mailbox asked for. */
    public const DAYS_WITHOUT_EMAIL = [1, 7];

    public const MAX_USES_WITHOUT_EMAIL = [1, 10, 50];

    public $timestamps = false;

    protected $fillable = ['member_id', 'token', 'max_uses', 'without_email', 'offers_help', 'expires_at', 'created_at'];

    protected function casts(): array
    {
        return [
            'max_uses' => 'integer',
            'uses' => 'integer',
            'without_email' => 'boolean',
            'offers_help' => 'boolean',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function url(): string
    {
        return route('invite_link.show', ['token' => $this->token]);
    }

    /**
     * Links with room left whose maker is still here: a registration begun through one may complete, even after
     * the link expires.
     *
     * @param  Builder<InviteLink>  $query
     * @return Builder<InviteLink>
     */
    public function scopeAdmitting(Builder $query): Builder
    {
        return $query
            ->where(static fn (Builder $room): Builder => $room->whereNull('max_uses')->orWhereColumn('uses', '<', 'max_uses'))
            ->whereHas('member', static fn (Builder $maker): Builder => $maker->where('is_login_rejected', false)->whereNull('withdrawal_started_at'));
    }

    /**
     * Links a new person may begin a registration through.
     *
     * @param  Builder<InviteLink>  $query
     * @return Builder<InviteLink>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->admitting()->where('expires_at', '>', now())
            ->when(! SiteMail::optionalForMembers(), static fn (Builder $mailed): Builder => $mailed->where('without_email', false))
            ->when(! SiteMail::enabled(), static fn (Builder $unmailed): Builder => $unmailed->where('without_email', true));
    }

    /**
     * Kept for a registration link's lifetime past the expiry, since the delete would take the registrations
     * still under way along.
     *
     * @return Builder<InviteLink>
     */
    public function prunable(): Builder
    {
        return static::where('expires_at', '<', now()->subMinutes((int) config('openpne.registration.token_ttl_minutes')));
    }
}
