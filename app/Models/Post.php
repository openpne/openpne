<?php

declare(strict_types=1);

namespace App\Models;

use App\Features\Post\Audience;
use App\Features\Post\PostKind;
use App\Files\PostAttachments;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a member wrote: a diary, a topic, an event, a comment on one, a timeline post, a talk message, a direct message.
 * Each kind keeps its own table; what they have in common is asked here.
 *
 * @property-read int|null $member_id
 * @property-read string|null $body
 */
abstract class Post extends Model
{
    use StoresTimesInUtc;

    /** Every kind names its own. */
    public const PostKind KIND = PostKind::Diary;

    /** The number of the post this one is under, or null. */
    public function under(): ?int
    {
        $column = static::KIND->parentColumn();
        $id = $column === null ? null : $this->getAttribute($column);

        return $id === null ? null : (int) $id;
    }

    /** The post this one is under, or itself; null when that post is gone. Its audience is this one's. */
    public function root(): ?self
    {
        return $this->under() === null ? $this : $this->{static::KIND->up()};
    }

    /** The group it is in; null for a diary, the timeline and their comments. */
    public function place(): ?Group
    {
        return static::KIND->audience() === Audience::Group ? $this->root()?->group : null;
    }

    /** @return BelongsTo<Member, $this> The author, or null once they have withdrawn. */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return HasMany<covariant Model, $this> pictures and other files, in the order they are shown */
    abstract public function images(): HasMany;

    /** @return HasMany<covariant Model, $this> */
    public function pictures(): HasMany
    {
        return PostAttachments::pictures($this->images());
    }

    /** @return HasMany<covariant Model, $this> */
    public function nonPictures(): HasMany
    {
        return PostAttachments::nonPictures($this->images());
    }
}
