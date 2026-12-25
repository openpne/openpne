<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Sticker;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A post that may be sent as a sticker, whose words are then its body (docs/internals/stickers.md). */
trait HasSticker
{
    /** @return BelongsTo<Sticker, $this> The registered picture it was sent as; `sticker` is the look of one made of words. */
    public function pictureSticker(): BelongsTo
    {
        return $this->belongsTo(Sticker::class, 'sticker_id');
    }
}
