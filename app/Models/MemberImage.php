<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\MemberImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Deleting the File cascades this row away.
#[Fillable(['member_id', 'file_id'])]
class MemberImage extends Model
{
    /** @use HasFactory<MemberImageFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
