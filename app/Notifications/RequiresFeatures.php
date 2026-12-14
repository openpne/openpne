<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Feature;

/** Units a notification needs beyond its own feature(), all of them on for it to send or show. */
interface RequiresFeatures
{
    /** @return list<Feature> */
    public static function alsoRequires(): array;
}
