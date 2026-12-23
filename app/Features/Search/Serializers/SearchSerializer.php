<?php

declare(strict_types=1);

namespace App\Features\Search\Serializers;

use App\Features\Diary\Serializers\DiarySerializer;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\Home\Serializers\HomeSerializer;
use App\Features\Timeline\Serializers\TimelinePostSerializer;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;

/** A result is the row its kind's own list draws. */
class SearchSerializer
{
    /**
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  a timeline post's chips; no other kind draws any
     * @return array<string, mixed>
     */
    public static function row(Diary|TimelinePost|GroupTopic|GroupEvent|Group $row, Member $viewer, array $reactions): array
    {
        return match (true) {
            $row instanceof Diary => DiarySerializer::summary($row),
            $row instanceof TimelinePost => TimelinePostSerializer::entry($row, $viewer, $reactions),
            $row instanceof Group => GroupSerializer::summary($row),
            default => HomeSerializer::activityEntry($row),
        };
    }
}
