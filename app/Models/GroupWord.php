<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A word only the people of one group understand: what it means in a line or two, and where it was first said.
 * Short on purpose. What wants headings, pictures or a list is a topic.
 */
#[Fillable(['group_id', 'member_id', 'word', 'meaning', 'group_message_id'])]
class GroupWord extends Model
{
    use StoresTimesInUtc;

    public const WORD_MAX = 40;

    public const MEANING_MAX = 200;

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<GroupMessage, $this> */
    public function firstSaid(): BelongsTo
    {
        return $this->belongsTo(GroupMessage::class, 'group_message_id');
    }
}
