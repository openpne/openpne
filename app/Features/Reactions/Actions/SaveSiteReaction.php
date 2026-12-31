<?php

declare(strict_types=1);

namespace App\Features\Reactions\Actions;

use App\Files\PostImages;
use App\Models\File;
use App\Models\SiteReaction;
use Illuminate\Http\UploadedFile;

/** The row is locked first so two edits at once cannot leave the superseded upload's File behind. */
class SaveSiteReaction
{
    public function __construct(private readonly PostImages $images) {}

    /** @param  array<string, mixed>  $attributes */
    public function __invoke(SiteReaction $reaction, array $attributes, ?UploadedFile $upload = null): SiteReaction
    {
        $replaced = $this->images->compensating(function (callable $store) use ($reaction, $attributes, $upload): ?File {
            if ($reaction->exists) {
                $reaction->newQuery()->whereKey($reaction->getKey())->lockForUpdate()->firstOrFail();
                $reaction->refresh();
            }

            $reaction->fill($attributes)->save();

            if ($upload === null) {
                return null;
            }

            $replaced = $reaction->file()->first();
            File::disown($replaced);
            $reaction->update(['file_id' => $store($upload, 'siteReaction', (int) $reaction->getKey())->getKey()]);

            return $replaced;
        });

        // After the commit: a byte deletion outside the database cannot be rolled back.
        $replaced?->delete();

        return $reaction->refresh();
    }
}
