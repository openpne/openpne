<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\StickerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A picture the site, or one group, offers as a sticker (docs/internals/stickers.md, "Pictures").
 * Deleting this row leaves its File behind, as BannerImage's does.
 */
#[Fillable(['group_id', 'name', 'file_id', 'is_enabled', 'sort_order'])]
class Sticker extends Model
{
    /** @use HasFactory<StickerFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    protected $attributes = ['is_enabled' => true];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean'];
    }

    /** @return BelongsTo<Group, $this> The group whose talk alone offers it, or null for the site's own. */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }
}
