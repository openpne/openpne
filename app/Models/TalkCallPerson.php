<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One browser in the voice call of a group's talk (docs/internals/talk-calls.md). Joining again makes a new row.
 *
 * @property int $id
 * @property int $group_id
 * @property int $member_id
 * @property CarbonInterface $seen_at
 */
class TalkCallPerson extends Model
{
    use StoresTimesInUtc;

    public const UPDATED_AT = null;

    protected $table = 'talk_call_people';

    protected $fillable = ['group_id', 'member_id', 'seen_at'];

    protected function casts(): array
    {
        return ['seen_at' => 'datetime'];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
