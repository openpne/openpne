<?php

namespace App\Models;

use App\Files\PostAttachments;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\GroupMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['group_id', 'member_id', 'in_reply_to_id', 'body', 'sticker', 'sticker_id'])]
class GroupMessage extends Model
{
    /** @use HasFactory<GroupMessageFactory> */
    use HasFactory;

    use HasLinkCard;
    use HasPoll;
    use HasReactions;
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['link_card_synced_at' => 'datetime', 'edited_at' => 'datetime'];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Member, $this> The author, or null once they have withdrawn. */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /**
     * @return HasMany<GroupMessageMention, $this> ascending by offset, the order EntityText requires
     *                                             and does not re-check
     */
    public function mentions(): HasMany
    {
        return $this->hasMany(GroupMessageMention::class)->orderBy('offset');
    }

    /** @return HasMany<GroupMessageImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(GroupMessageImage::class)->orderBy('number')->orderBy('id');
    }

    /** @return HasMany<GroupMessageImage, $this> */
    public function pictures(): HasMany
    {
        return PostAttachments::pictures($this->images());
    }

    /** @return BelongsTo<Sticker, $this> The registered picture it was sent as; `sticker` is the look of one made of words. */
    public function pictureSticker(): BelongsTo
    {
        return $this->belongsTo(Sticker::class, 'sticker_id');
    }
}
