<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a tool keeps. The site never reads what is in it.
 *
 * @property string $data JSON as the tool gave it; not cast, since a decoded {} would come back as []
 * @property int|null $member_id in whose browser it was last written, which is not proof that they meant it
 */
#[Fillable(['group_tool_id', 'member_id', 'data', 'version'])]
class GroupToolRecord extends Model
{
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    /** @return BelongsTo<GroupTool, $this> */
    public function tool(): BelongsTo
    {
        return $this->belongsTo(GroupTool::class, 'group_tool_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
