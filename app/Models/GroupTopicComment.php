<?php

namespace App\Models;

use App\Features\Post\PostKind;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use Database\Factories\GroupTopicCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['group_topic_id', 'member_id', 'number', 'body', 'sticker', 'sticker_id'])]
class GroupTopicComment extends Post
{
    public const PostKind KIND = PostKind::TopicComment;

    use HasLinkCard;
    use HasPoll;
    use HasReactions;
    use HasSticker;

    protected function casts(): array
    {
        return ['link_card_synced_at' => 'datetime'];
    }

    /** @use HasFactory<GroupTopicCommentFactory> */
    use HasFactory;

    /** @return BelongsTo<GroupTopic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(GroupTopic::class, 'group_topic_id');
    }

    /** @return HasMany<GroupTopicCommentImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(GroupTopicCommentImage::class, 'post_id')->orderBy('number')->orderBy('id');
    }
}
