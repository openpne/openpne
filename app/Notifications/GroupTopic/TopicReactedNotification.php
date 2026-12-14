<?php

declare(strict_types=1);

namespace App\Notifications\GroupTopic;

use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Support\Feature;

final class TopicReactedNotification extends ReactionReceivedNotification
{
    public static function feature(): Feature
    {
        return Feature::GroupTopic;
    }
}
