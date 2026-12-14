<?php

declare(strict_types=1);

namespace App\Notifications\GroupEvent;

use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Support\Feature;

final class EventReactedNotification extends ReactionReceivedNotification
{
    public static function feature(): Feature
    {
        return Feature::GroupEvent;
    }
}
