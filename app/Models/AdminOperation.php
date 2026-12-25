<?php

namespace App\Models;

use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One operation by an administrator (docs/internals/administrators.md, "Operation history").
 *
 * @property int $id
 * @property int|null $actor_id null from the command line
 * @property AdminOperationType $operation
 * @property int|null $member_id the member operated on, or the author of the content
 * @property AdminOperationSubject|null $subject
 * @property int|null $subject_id
 * @property array<string, mixed>|null $details
 * @property Carbon $created_at
 */
class AdminOperation extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public const KEPT_YEARS = 1;

    public const UPDATED_AT = null;

    protected $fillable = ['actor_id', 'operation', 'member_id', 'subject', 'subject_id', 'details'];

    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'operation' => AdminOperationType::class,
            'member_id' => 'integer',
            'subject' => AdminOperationSubject::class,
            'subject_id' => 'integer',
            'details' => 'array',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'actor_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /**
     * Leaves out a kind of operation this version does not know, as after going back from a later one,
     * where reading the row would fail the whole list.
     *
     * @param  Builder<AdminOperation>  $query
     */
    #[Scope]
    protected function known(Builder $query): void
    {
        $query->whereIn('operation', array_column(AdminOperationType::cases(), 'value'))
            ->where(fn (Builder $query) => $query->whereNull('subject')->orWhereIn('subject', array_column(AdminOperationSubject::cases(), 'value')));
    }

    /** @return Builder<AdminOperation> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subYears(self::KEPT_YEARS));
    }
}
