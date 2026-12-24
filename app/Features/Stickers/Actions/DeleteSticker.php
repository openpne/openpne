<?php

declare(strict_types=1);

namespace App\Features\Stickers\Actions;

use App\Models\Sticker;

/** The messages sent as it stay, as its name in words: the foreign key lets go of them. */
class DeleteSticker
{
    public function __invoke(Sticker $sticker): void
    {
        $file = $sticker->file()->first();
        $sticker->delete();
        $file?->delete();
    }
}
