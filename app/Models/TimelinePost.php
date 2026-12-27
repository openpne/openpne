<?php

namespace App\Models;

use App\Files\PostAttachments;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use App\Models\Concerns\StoresTimesInUtc;
use App\Support\Visibility;
use Database\Factories\TimelinePostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['member_id', 'in_reply_to_id', 'body', 'visibility', 'sticker', 'sticker_id'])]
class TimelinePost extends Model
{
    use StoresTimesInUtc;

    /**
     * The site-wide time axis. A feed read along it names it, because MariaDB otherwise walks from the
     * newest post down to a cursor (docs/internals/ordering.md, "A window of the axis").
     */
    public const TIME_AXIS_INDEX = 'timeline_posts_in_reply_to_id_created_at_id_index';

    /** @use HasFactory<TimelinePostFactory> */
    use HasFactory;

    use HasLinkCard;
    use HasPoll;
    use HasReactions;
    use HasSticker;

    protected function casts(): array
    {
        return [
            'link_card_synced_at' => 'datetime',
            'edited_at' => 'datetime',
            'visibility' => Visibility::class,
        ];
    }

    /** Who really reads it: one stored as open to the web, by OpenPNE 3 or an earlier release, is open to the members. */
    public function audience(): Visibility
    {
        return $this->visibility === Visibility::Open ? Visibility::Members : $this->visibility;
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<TimelinePost, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'in_reply_to_id');
    }

    /** @return HasMany<TimelinePost, $this> oldest first by id, as OpenPNE 3 reads them */
    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'in_reply_to_id')->orderBy('id');
    }

    /**
     * Newest first, so an eager load capped by `limit()` keeps the tail of the thread rather than
     * its head; the caller flips the loaded rows back to reading order.
     *
     * @return HasMany<TimelinePost, $this>
     */
    public function recentReplies(): HasMany
    {
        return $this->hasMany(self::class, 'in_reply_to_id')->orderByDesc('id');
    }

    /** @return HasMany<TimelinePostImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(TimelinePostImage::class)->orderBy('number')->orderBy('id');
    }

    /** @return HasMany<TimelinePostImage, $this> */
    public function pictures(): HasMany
    {
        return PostAttachments::pictures($this->images());
    }

    /**
     * @return HasMany<TimelinePostMention, $this> ascending by offset, the order EntityText requires
     *                                             and does not re-check
     */
    public function mentions(): HasMany
    {
        return $this->hasMany(TimelinePostMention::class)->orderBy('offset');
    }

    /**
     * @return HasMany<TimelinePostTag, $this> ascending by offset, the order EntityText requires and
     *                                         does not re-check
     */
    public function tags(): HasMany
    {
        return $this->hasMany(TimelinePostTag::class)->orderBy('offset');
    }

    /**
     * Every tag is linkable now, and this stays the one seam a scoped surface would answer at
     * (docs/internals/timeline.md, "Why `linkableTags()` still exists").
     *
     * @return Collection<int, TimelinePostTag>
     */
    public function linkableTags(): Collection
    {
        return $this->tags;
    }
}
