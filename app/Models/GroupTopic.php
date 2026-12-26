<?php

namespace App\Models;

use App\Files\PostAttachments;
use App\Models\Concerns\CarriesLinkCards;
use App\Models\Concerns\HasLinkCards;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\StoresTimesInUtc;
use App\Support\BodyFormat;
use Database\Factories\GroupTopicFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['group_id', 'member_id', 'name', 'body', 'bumped_at', 'edited_at', 'format'])]
class GroupTopic extends Model implements CarriesLinkCards
{
    /** @use HasFactory<GroupTopicFactory> */
    use HasFactory;

    use HasLinkCards;
    use HasPoll;
    use HasReactions;
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return [
            'link_card_synced_at' => 'datetime',
            'bumped_at' => 'datetime',
            'edited_at' => 'datetime',
            'format' => BodyFormat::class,
        ];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<Member, $this> The author, or null once they have withdrawn. */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<GroupMessage, $this> the last of them, which names the topic */
    public function talkTo(): BelongsTo
    {
        return $this->belongsTo(GroupMessage::class, 'talk_to_id');
    }

    /** @return BelongsTo<GroupMessage, $this> the first of the talk messages it was made from (docs/internals/group-talk.md, "Keeping what was said") */
    public function talkFrom(): BelongsTo
    {
        return $this->belongsTo(GroupMessage::class, 'talk_from_id');
    }

    /** @return HasMany<GroupTopicComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(GroupTopicComment::class);
    }

    /** @return HasMany<GroupTopicImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(GroupTopicImage::class, 'post_id')->orderBy('number')->orderBy('id');
    }

    /** @return HasMany<GroupTopicImage, $this> */
    public function pictures(): HasMany
    {
        return PostAttachments::pictures($this->images());
    }

    /** @return HasMany<GroupTopicImage, $this> */
    public function nonPictures(): HasMany
    {
        return PostAttachments::nonPictures($this->images());
    }
}
