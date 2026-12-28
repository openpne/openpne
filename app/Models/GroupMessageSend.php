<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * That a member's message was written, under the key their page sent with it, so that sending it again after a lost
 * answer writes nothing. It outlives the message, or one deleted meanwhile would be written anew
 * (docs/internals/group-talk.md, "Sent once").
 *
 * @property int $id
 * @property int $member_id
 * @property string $send_key
 * @property int|null $group_message_id
 */
class GroupMessageSend extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public const UPDATED_AT = null;

    /** The key lives in the open page, so this is how long a page may stand between the two presses. */
    public const KEPT_DAYS = 7;

    protected $fillable = ['member_id', 'send_key', 'group_message_id'];

    public static function named(Member $member, string $key): ?self
    {
        return self::query()->where('member_id', $member->getKey())->where('send_key', $key)->first();
    }

    /** @return BelongsTo<GroupMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(GroupMessage::class, 'group_message_id');
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::KEPT_DAYS));
    }
}
