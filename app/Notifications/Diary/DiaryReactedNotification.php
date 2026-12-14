<?php

declare(strict_types=1);

namespace App\Notifications\Diary;

use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Support\Feature;

final class DiaryReactedNotification extends ReactionReceivedNotification
{
    public static function feature(): Feature
    {
        return Feature::Diary;
    }
}
