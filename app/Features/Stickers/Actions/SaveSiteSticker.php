<?php

declare(strict_types=1);

namespace App\Features\Stickers\Actions;

use App\Files\PostImages;
use App\Models\File;
use App\Models\Sticker;
use Illuminate\Http\UploadedFile;

/** The row is locked first so two edits at once cannot leave the superseded upload's File behind. */
class SaveSiteSticker
{
    public function __construct(private readonly PostImages $images) {}

    /** @param  array<string, mixed>  $attributes */
    public function __invoke(Sticker $sticker, array $attributes, ?UploadedFile $upload = null): Sticker
    {
        $replaced = $this->images->compensating(function (callable $store) use ($sticker, $attributes, $upload): ?File {
            if ($sticker->exists) {
                $sticker->newQuery()->whereKey($sticker->getKey())->lockForUpdate()->firstOrFail();
                $sticker->refresh();
            }

            $sticker->fill($attributes)->save();

            if ($upload === null) {
                return null;
            }

            $replaced = $sticker->file()->first();
            File::disown($replaced);
            $sticker->update(['file_id' => $store($upload, 'sticker', (int) $sticker->getKey())->getKey()]);

            return $replaced;
        });

        // After the commit: a byte deletion outside the database cannot be rolled back.
        $replaced?->delete();

        return $sticker->refresh();
    }
}
