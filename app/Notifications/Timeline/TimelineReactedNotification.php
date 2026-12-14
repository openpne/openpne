<?php

declare(strict_types=1);

namespace App\Notifications\Timeline;

use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Support\Feature;

final class TimelineReactedNotification extends ReactionReceivedNotification
{
    public static function feature(): Feature
    {
        return Feature::Timeline;
    }
}
