<?php

namespace App\Models;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Files\PostAttachments;
use App\Models\Concerns\HasLinkCard;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\HasSticker;
use App\Models\Concerns\StoresTimesInUtc;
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

    /** @return BelongsTo<ImportedAuthor, $this> who said it in the service it was imported from (docs/internals/talk-import.md) */
    public function importedAuthor(): BelongsTo
    {
        return $this->belongsTo(ImportedAuthor::class);
    }

    /**
     * Who is shown as having said it: the member, or for an imported message nobody here has been linked to, the name it
     * came with. Null for a withdrawn member, one linked to an imported author included.
     *
     * @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null
     */
    public function speaker(): ?array
    {
        return $this->author === null ? $this->unlinkedAuthor()?->ref() : MemberRefSerializer::ref($this->author);
    }

    /** {@see speaker()}, by name alone. */
    public function speakerName(): ?string
    {
        return $this->author === null ? $this->unlinkedAuthor()?->name : $this->author->name;
    }

    private function unlinkedAuthor(): ?ImportedAuthor
    {
        $author = $this->imported_author_id === null ? null : $this->importedAuthor;

        return $author?->linked_at === null ? $author : null;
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
}
