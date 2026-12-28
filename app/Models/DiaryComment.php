<?php

namespace App\Models;

use App\Features\Diary\DiaryAccess;
use App\Files\PostAttachments;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\DiaryCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['diary_id', 'member_id', 'number', 'body', 'sticker', 'sticker_id'])]
class DiaryComment extends Model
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

    /** @use HasFactory<DiaryCommentFactory> */
    use HasFactory;

    /** @return BelongsTo<Diary, $this> */
    public function diary(): BelongsTo
    {
        return $this->belongsTo(Diary::class);
    }

    /** @return BelongsTo<Member, $this> The author, or null once they have withdrawn. */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return HasMany<DiaryCommentImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(DiaryCommentImage::class)->orderBy('id');
    }

    /** @return HasMany<DiaryCommentImage, $this> */
    public function pictures(): HasMany
    {
        return PostAttachments::pictures($this->images());
    }

    /** @return HasMany<DiaryCommentImage, $this> */
    public function nonPictures(): HasMany
    {
        return PostAttachments::nonPictures($this->images());
    }

    /**
     * OpenPNE 3 lets the comment author or the diary author delete a comment, and the owner of an AI account the account's comment where they can read the diary; a withdrawn author
     * (member_id null) can no longer act. A guest never can, though the thread is readable on a
     * web-public diary.
     */
    public function isDeletableBy(?Member $member): bool
    {
        if ($member === null) {
            return false;
        }

        return $this->offersDeleteTo($member)
            && (! $member->isOwnerOf($this->member) || DiaryAccess::canView($member, $this->diary));
    }

    /** {@see isDeletableBy()} for a comment on a diary already drawn to the member, without asking its audience again per row. */
    public function offersDeleteTo(?Member $member): bool
    {
        return $member !== null
            && (($this->member_id !== null && $member->is($this->member))
                || $member->is($this->diary->member)
                || $member->isOwnerOf($this->member));
    }
}
