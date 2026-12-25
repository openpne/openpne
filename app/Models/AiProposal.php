<?php

declare(strict_types=1);

namespace App\Models;

use App\Features\AiProposals\ProposalAction;
use App\Features\AiProposals\ProposalCategory;
use App\Features\AiProposals\ProposalState;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What an AI account asks an administrator to do. The row alone changes nothing on the site (docs/internals/ai-proposals.md).
 *
 * @property int $id
 * @property int $proposer_id the AI account
 * @property ProposalAction $action
 * @property int|null $member_id
 * @property list<array{type: string, id: int, version: string, quote: string|null}> $posts the post it is about, or those a login would be stopped for; none for a setting
 * @property ProposalCategory $category Other for a setting, which has none
 * @property array{key: string, before: string, after: string}|null $setting the values as they are stored
 * @property string|null $explanation
 * @property ProposalState $state
 * @property string $target
 * @property string|null $waiting_target
 * @property Carbon $expires_at
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 */
class AiProposal extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public const DAYS = 7;

    public const KEPT_YEARS = 1;

    protected $fillable = [
        'proposer_id', 'action', 'member_id', 'posts', 'setting', 'category', 'explanation',
        'state', 'target', 'waiting_target', 'expires_at', 'decided_by', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'proposer_id' => 'integer',
            'member_id' => 'integer',
            'decided_by' => 'integer',
            'action' => ProposalAction::class,
            'category' => ProposalCategory::class,
            'state' => ProposalState::class,
            'posts' => 'array',
            'setting' => 'array',
            'expires_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** @param  Builder<AiProposal>  $query */
    #[Scope]
    protected function waiting(Builder $query): void
    {
        $query->where('state', ProposalState::Waiting)->where('expires_at', '>', now());
    }

    /** @return BelongsTo<Member, $this> */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'proposer_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'decided_by');
    }

    /** One nobody answered goes with its text; the outcome of the others is kept as long as the operation history. */
    public function prunable(): Builder
    {
        return static::where(fn (Builder $any) => $any
            ->where(fn (Builder $unanswered) => $unanswered->where('state', ProposalState::Waiting)->where('expires_at', '<=', now()))
            ->orWhere('created_at', '<', now()->subYears(self::KEPT_YEARS)));
    }
}
