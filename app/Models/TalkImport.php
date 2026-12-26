<?php

declare(strict_types=1);

namespace App\Models;

use App\Features\TalkImport\ImportSource;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A conversation of another service, and the group its messages went into (docs/internals/talk-import.md). */
#[Fillable(['group_id', 'source', 'origin'])]
class TalkImport extends Model
{
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['source' => ImportSource::class];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
