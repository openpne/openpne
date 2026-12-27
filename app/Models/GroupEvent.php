<?php

namespace App\Models;

use App\Casts\CivilDate;
use App\Files\PostAttachments;
use App\Models\Concerns\CarriesLinkCards;
use App\Models\Concerns\HasLinkCards;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Models\Concerns\StoresTimesInUtc;
use App\Support\BodyFormat;
use Database\Factories\GroupEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['group_id', 'member_id', 'name', 'body', 'bumped_at', 'edited_at', 'open_date', 'open_time', 'open_date_comment', 'area', 'application_deadline', 'capacity', 'accepts_waiting', 'format'])]
class GroupEvent extends Model implements CarriesLinkCards
{
    /** @use HasFactory<GroupEventFactory> */
    use HasFactory;

    use HasLinkCards;
    use HasPoll;
    use HasReactions;
    use StoresTimesInUtc;

    /** The counts that make up headcount(), for withCount(). */
    public const HEADS = ['participants', 'nonMembers'];

    protected $attributes = ['accepts_waiting' => true];

    protected function casts(): array
    {
        return [
            'link_card_synced_at' => 'datetime',
            'bumped_at' => 'datetime',
            'edited_at' => 'datetime',
            'open_date' => CivilDate::class,
            'application_deadline' => CivilDate::class,
            'capacity' => 'integer',
            'accepts_waiting' => 'boolean',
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

    /** @return BelongsTo<GroupEventSeries, $this> the same occasion in other years, or null */
    public function series(): BelongsTo
    {
        return $this->belongsTo(GroupEventSeries::class, 'group_event_series_id');
    }

    /** @return HasMany<GroupEventComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(GroupEventComment::class);
    }

    /** @return HasMany<GroupEventImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(GroupEventImage::class, 'post_id')->orderBy('number')->orderBy('id');
    }

    /** @return HasMany<GroupEventImage, $this> */
    public function pictures(): HasMany
    {
        return PostAttachments::pictures($this->images());
    }

    /** @return HasMany<GroupEventImage, $this> */
    public function nonPictures(): HasMany
    {
        return PostAttachments::nonPictures($this->images());
    }

    /** @return BelongsToMany<Member, $this> */
    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'group_event_members')->withPivot('group_event_slot_id')->withTimestamps();
    }

    /** @return HasMany<GroupEventMember, $this> */
    public function eventMembers(): HasMany
    {
        return $this->hasMany(GroupEventMember::class);
    }

    /** @return HasMany<GroupEventNonMember, $this> those the organizer signed up, who have no account */
    public function nonMembers(): HasMany
    {
        return $this->hasMany(GroupEventNonMember::class);
    }

    /** @return HasMany<GroupEventSlot, $this> in the order of the form; an event with any has no capacity of its own */
    public function slots(): HasMany
    {
        return $this->hasMany(GroupEventSlot::class)->orderBy('position')->orderBy('id');
    }

    /** OpenPNE 3 `isClosed`. */
    public function isClosed(): bool
    {
        return now()->greaterThan($this->open_date->copy()->addDay());
    }

    /** OpenPNE 3 `isExpired`. */
    public function isExpired(): bool
    {
        return $this->application_deadline !== null
            && now()->greaterThan($this->application_deadline->copy()->addDay());
    }

    /** OpenPNE 3 `isAtCapacity`. A capacity beside slots is one that a release without them saved, and counts for nothing. */
    public function isFull(): bool
    {
        return $this->capacity !== null && $this->participantCount() >= $this->capacity && $this->slots->isEmpty();
    }

    public function isParticipant(Member $member): bool
    {
        return $this->participants()->whereKey($member->getKey())->exists();
    }

    /** Everybody who takes part, with an account or without. */
    public function participantCount(): int
    {
        return $this->participants()->count() + $this->nonMembers()->count();
    }

    /** The same from what withCount(self::HEADS) read, for a row of a list. */
    public function headcount(): int
    {
        if (! isset($this->attributes['participants_count'], $this->attributes['non_members_count'])) {
            $this->loadCount(self::HEADS);
        }

        return (int) $this->getAttribute('participants_count') + (int) $this->getAttribute('non_members_count');
    }
}
