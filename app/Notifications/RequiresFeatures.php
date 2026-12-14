<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Feature;

/** Units a notification needs beyond its own feature(); the send gate and the feed filter read both through FeatureNotificationMap::enabled(). */
interface RequiresFeatures
{
    /** @return list<Feature> */
    public static function alsoRequires(): array;
}
