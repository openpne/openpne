<?php

namespace App\Files;

use App\Models\File;

class CoverRungs
{
    /**
     * The two `srcset` rungs of a 3:1 header image, up to twice the 720px content column.
     *
     * @return array{coverUrl: string|null, coverUrlLarge: string|null}
     */
    public static function of(?File $file): array
    {
        $format = $file === null ? null : ImageLadder::variantFormat();

        return [
            'coverUrl' => $file?->thumbnailUrl(750, 250, square: true, outputFormat: $format),
            'coverUrlLarge' => $file?->thumbnailUrl(1500, 500, square: true, outputFormat: $format),
        ];
    }
}
