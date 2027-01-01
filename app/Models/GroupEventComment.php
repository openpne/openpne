<?php

namespace App\Models;

use App\Features\Post\PostKind;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use Database\Factories\GroupEventCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['group_event_id', 'member_id', 'number', 'body', 'sticker', 'sticker_id'])]
class GroupEventComment extends Post
{
    public const PostKind KIND = PostKind::EventComment;

    use HasLinkCard;
    use HasPoll;
    use HasReactions;
    use HasSticker;

    protected function casts(): array
    {
        return ['link_card_synced_at' => 'datetime'];
    }

    /** @use HasFactory<GroupEventCommentFactory> */
    use HasFactory;

    /** @return BelongsTo<GroupEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(GroupEvent::class, 'group_event_id');
    }

    /** @return HasMany<GroupEventCommentImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(GroupEventCommentImage::class, 'post_id')->orderBy('number')->orderBy('id');
    }
}
