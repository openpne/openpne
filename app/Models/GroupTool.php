<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A small program a member chose, wrote or had their AI make, placed in a group for everyone in it (docs/internals/group-tools.md).
 * No address of the site may answer with `html` as a page: only the sandboxed frame runs it.
 *
 * @property string $html
 * @property string|null $previous_html what it was before the last change, to go back to
 * @property Carbon $html_changed_at
 * @property string|null $sample the shipped mini app it began as (App\Features\GroupTools\MiniAppSamples)
 * @property bool $is_as_shipped
 */
#[Fillable(['group_id', 'member_id', 'editor_id', 'name', 'html', 'previous_html', 'html_changed_at', 'sample', 'is_as_shipped', 'records_version'])]
class GroupTool extends Model
{
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['html_changed_at' => 'datetime', 'is_as_shipped' => 'boolean', 'records_version' => 'integer'];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Member, $this> who placed it, or null once they have withdrawn */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Member, $this> who changed it last, or null where nobody has or they have withdrawn */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'editor_id');
    }

    /** @return HasMany<GroupToolRecord, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(GroupToolRecord::class);
    }
}
