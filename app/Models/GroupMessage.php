<?php

namespace App\Models;

use App\Files\PostAttachments;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use App\Models\Concerns\StoresTimesInUtc;
use App\Support\ChatPreview;
use Database\Factories\GroupMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['group_id', 'member_id', 'in_reply_to_id', 'body', 'sticker', 'sticker_id'])]
class GroupMessage extends Model
{
    /** @use HasFactory<GroupMessageFactory> */
    use HasFactory;

    use HasLinkCard;
    use HasPoll;
    use HasReactions;
    use HasSticker;
    use StoresTimesInUtc;

    /** A talk by time, its author behind the order (docs/internals/ordering.md, "The index of a deep page"). */
    public const TIME_AXIS_INDEX = 'group_messages_group_id_created_at_id_member_id_index';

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

    /** @return HasOne<GroupCalendarEntry, $this> the entry made from it (docs/internals/group-calendar.md) */
    public function calendarEntry(): HasOne
    {
        return $this->hasOne(GroupCalendarEntry::class);
    }

    /** @return HasOne<Todo, $this> the to-do made from it (docs/internals/group-todo.md), which its members alone see */
    public function todo(): HasOne
    {
        return $this->hasOne(Todo::class);
    }

    /** @return HasMany<GroupTopic, $this> the topics made from a stretch of talk that ends here (docs/internals/group-talk.md, "Keeping what was said") */
    public function keptTopics(): HasMany
    {
        return $this->hasMany(GroupTopic::class, 'talk_to_id')->orderBy('id');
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

    /** Nothing but pictures or files would leave the mail blank. */
    public function mailBody(): string
    {
        return (string) $this->body !== '' ? $this->body : ChatPreview::imagesLine($this->pictures()->exists(), $this->images()->exists());
    }
}
