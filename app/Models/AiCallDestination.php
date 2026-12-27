<?php

declare(strict_types=1);

namespace App\Models;

use App\Features\AiAccount\Calls\DestinationKind;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Who is told when an AI account is called (docs/internals/ai-calls.md).
 *
 * @property int $id
 * @property int $member_id the AI account
 * @property DestinationKind $kind
 * @property string $url encrypted, as an address can be all it takes to post there
 * @property string $secret encrypted: the signing key, or the bearer token of a Claude task
 * @property string|null $credential
 * @property Carbon|null $expires_at
 * @property Carbon|null $paused_at
 * @property int $failures calls in a row that did not get through
 * @property Carbon|null $failed_at
 */
#[Hidden(['url', 'secret'])]
class AiCallDestination extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    protected $fillable = ['member_id', 'kind', 'url', 'secret', 'credential', 'expires_at', 'paused_at', 'failures', 'failed_at'];

    protected function casts(): array
    {
        return [
            'member_id' => 'integer', 'failures' => 'integer',
            'kind' => DestinationKind::class, 'url' => 'encrypted', 'secret' => 'encrypted',
            'expires_at' => 'datetime', 'paused_at' => 'datetime', 'failed_at' => 'datetime',
        ];
    }

    /** @param  Builder<AiCallDestination>  $query */
    #[Scope]
    protected function listening(Builder $query): void
    {
        $query->whereNull('paused_at')->where(fn (Builder $any) => $any->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** @param  Builder<AiCallDestination>  $query */
    #[Scope]
    protected function ownersOwn(Builder $query): void
    {
        $query->whereIn('kind', DestinationKind::ownersOwn());
    }

    public function isListening(): bool
    {
        return $this->paused_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /** Saved, and its receiver has not sent the challenge back yet. */
    public function isUnconfirmed(): bool
    {
        return $this->paused_at !== null && $this->failures === 0;
    }

    /** Not once APP_KEY has changed: the page then has to work still, so that a new one can be set. */
    public function isReadable(): bool
    {
        try {
            return $this->url !== '' && $this->secret !== '';
        } catch (DecryptException) {
            return false;
        }
    }

    /** Subscriptions, which alone expire. */
    public function prunable(): Builder
    {
        return static::where('expires_at', '<=', now());
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
