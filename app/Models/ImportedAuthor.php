<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use App\Support\AvatarColor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Who wrote imported posts, by the name they had there; not a member until linked to one (docs/internals/importing.md). */
#[Fillable(['origin', 'name'])]
class ImportedAuthor extends Model
{
    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['linked_at' => 'datetime'];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return HasMany<GroupMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(GroupMessage::class);
    }

    /** @return HasMany<GroupTopic, $this> */
    public function topics(): HasMany
    {
        return $this->hasMany(GroupTopic::class);
    }

    /** @return HasMany<GroupTopicComment, $this> */
    public function topicComments(): HasMany
    {
        return $this->hasMany(GroupTopicComment::class);
    }

    /**
     * In the shape of a member's reference. The id is negative: it tells two of them apart, and there is no profile to
     * open behind it.
     *
     * @return array{id: int, name: string, imageUrl: null, avatarColor: string, isAi: false}
     */
    public function ref(): array
    {
        $colors = array_values(array_filter(AvatarColor::cases(), static fn (AvatarColor $color): bool => $color !== AvatarColor::Gray));

        return [
            'id' => -(int) $this->getKey(),
            'name' => $this->name,
            'imageUrl' => null,
            'avatarColor' => $colors[(int) $this->getKey() % count($colors)]->hex(),
            'isAi' => false,
        ];
    }
}
