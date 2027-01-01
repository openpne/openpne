<?php

namespace App\Models;

use App\Features\Post\PostKind;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use Database\Factories\DiaryCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['diary_id', 'member_id', 'number', 'body', 'sticker', 'sticker_id'])]
class DiaryComment extends Post
{
    public const PostKind KIND = PostKind::DiaryComment;

    use HasLinkCard;
    use HasPoll;
    use HasReactions;
    use HasSticker;

    protected function casts(): array
    {
        return ['link_card_synced_at' => 'datetime'];
    }

    /** @use HasFactory<DiaryCommentFactory> */
    use HasFactory;

    /** @return BelongsTo<Diary, $this> */
    public function diary(): BelongsTo
    {
        return $this->belongsTo(Diary::class);
    }

    /** @return HasMany<DiaryCommentImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(DiaryCommentImage::class)->orderBy('id');
    }
}
