<?php

declare(strict_types=1);

namespace App\Features\Stickers\Actions;

use App\Models\File;
use App\Models\Sticker;
use Illuminate\Support\Facades\DB;

/**
 * The messages sent as it stay, as its name in words: the foreign key lets go of them. The row is locked before
 * its file is read, so a picture being replaced meanwhile is not left behind.
 */
class DeleteSticker
{
    public function __invoke(Sticker $sticker): void
    {
        $file = DB::transaction(function () use ($sticker): ?File {
            $file = Sticker::whereKey($sticker->getKey())->lockForUpdate()->first()?->file;
            $sticker->delete();

            return $file;
        });

        // After the commit: a byte deletion outside the database cannot be rolled back.
        $file?->delete();
    }
}
