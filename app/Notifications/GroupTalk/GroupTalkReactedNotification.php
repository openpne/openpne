<?php

declare(strict_types=1);

namespace App\Notifications\GroupTalk;

use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Support\Feature;

final class GroupTalkReactedNotification extends ReactionReceivedNotification
{
    public static function feature(): Feature
    {
        return Feature::GroupTalk;
    }
}
