<?php

namespace App\Models;

use App\Files\PostAttachments;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\GroupEventCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['group_event_id', 'member_id', 'number', 'body', 'sticker', 'sticker_id'])]
class GroupEventComment extends Model
{
    use HasLinkCard;
    use HasPoll;
    use HasReactions;
    use HasSticker;
    use StoresTimesInUtc;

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

    /** @return BelongsTo<Member, $this> The author, or null once they have withdrawn. */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return HasMany<GroupEventCommentImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(GroupEventCommentImage::class, 'post_id')->orderBy('number')->orderBy('id');
    }

    /** @return HasMany<GroupEventCommentImage, $this> */
    public function pictures(): HasMany
    {
        return PostAttachments::pictures($this->images());
    }

    /** @return HasMany<GroupEventCommentImage, $this> */
    public function nonPictures(): HasMany
    {
        return PostAttachments::nonPictures($this->images());
    }
}
