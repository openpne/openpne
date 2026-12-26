<?php

namespace App\Models;

use App\Files\PostAttachments;
use App\Models\Concerns\HasImportedAuthor;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\GroupTopicCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['group_topic_id', 'member_id', 'number', 'body', 'sticker', 'sticker_id'])]
class GroupTopicComment extends Model
{
    use HasImportedAuthor;
    use HasLinkCard;
    use HasPoll;
    use HasReactions;
    use HasSticker;
    use StoresTimesInUtc;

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

    /** @return BelongsTo<Member, $this> The author, or null once they have withdrawn. */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    protected function writer(): ?Member
    {
        return $this->member;
    }

    /** @return HasMany<GroupTopicCommentImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(GroupTopicCommentImage::class, 'post_id')->orderBy('number')->orderBy('id');
    }

    /** @return HasMany<GroupTopicCommentImage, $this> */
    public function pictures(): HasMany
    {
        return PostAttachments::pictures($this->images());
    }

    /** @return HasMany<GroupTopicCommentImage, $this> */
    public function nonPictures(): HasMany
    {
        return PostAttachments::nonPictures($this->images());
    }
}
