<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\BannerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['name', 'is_use_html', 'html', 'markdown'])]
class Banner extends Model
{
    /** @use HasFactory<BannerFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['is_use_html' => 'boolean'];
    }

    /** @return BelongsToMany<BannerImage, $this> */
    public function images(): BelongsToMany
    {
        return $this->belongsToMany(BannerImage::class, 'banner_use_images')->withTimestamps();
    }

    public function randomImage(): ?BannerImage
    {
        return $this->images()->inRandomOrder()->first();
    }
}
