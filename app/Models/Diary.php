<?php

namespace App\Models;

use App\Features\Post\PostKind;
use App\Models\Concerns\CarriesLinkCards;
use App\Models\Concerns\HasLinkCards;
use App\Models\Concerns\HasPoll;
use App\Models\Concerns\HasReactions;
use App\Support\BodyFormat;
use App\Support\Visibility;
use Database\Factories\DiaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['member_id', 'title', 'body', 'visibility', 'format'])]
class Diary extends Post implements CarriesLinkCards
{
    public const PostKind KIND = PostKind::Diary;

    /** @use HasFactory<DiaryFactory> */
    use HasFactory;

    use HasLinkCards;
    use HasPoll;
    use HasReactions;

    protected function casts(): array
    {
        return [
            'link_card_synced_at' => 'datetime',
            'visibility' => Visibility::class,
            'format' => BodyFormat::class,
        ];
    }

    /** @return HasMany<DiaryComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(DiaryComment::class);
    }

    /** @return HasMany<DiaryImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(DiaryImage::class)->orderBy('number')->orderBy('id');
    }
}
