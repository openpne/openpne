<?php

namespace App\Features\Banner\Actions;

use App\Models\BannerImage;
use App\Models\File;
use Illuminate\Support\Facades\DB;

/**
 * The FK cascade runs files→banner_images and not the reverse, so dropping the row leaves its File
 * behind to be deleted here. The row is locked and dropped inside one transaction so a concurrent
 * replace cannot orphan its File.
 */
class DeleteBannerImage
{
    public function __invoke(BannerImage $image): void
    {
        $file = DB::transaction(function () use ($image): ?File {
            $locked = $image->newQuery()->whereKey($image->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return null;
            }

            $file = $locked->file()->first();
            $locked->delete();

            return $file;
        });

        // After the commit: a byte deletion outside the database cannot be rolled back.
        $file?->delete();
    }
}
