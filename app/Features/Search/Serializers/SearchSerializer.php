<?php

declare(strict_types=1);

namespace App\Features\Search\Serializers;

use App\Features\Diary\Serializers\DiarySerializer;
use App\Features\DirectMessage\Serializers\ConversationMessageSerializer;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupCalendar\Serializers\CalendarSerializer;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\Home\Serializers\HomeSerializer;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Timeline\Serializers\TimelinePostSerializer;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\SearchExcerpt;
use Illuminate\Support\Carbon;

/** A result is the row its kind's own list draws; a message, which says little on its own, is quoted around the term. */
class SearchSerializer
{
    /**
     * @param  list<string>  $terms
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  a timeline post's chips; no other kind draws any
     * @return array<string, mixed>
     */
    public static function row(Diary|TimelinePost|GroupTopic|GroupEvent|GroupCalendarEntry|Group|GroupMessage|DirectMessage $row, Member $viewer, array $terms, array $reactions): array
    {
        return match (true) {
            $row instanceof Diary => DiarySerializer::summary($row),
            $row instanceof TimelinePost => TimelinePostSerializer::entry($row, $viewer, $reactions),
            $row instanceof Group => GroupSerializer::summary($row),
            $row instanceof GroupCalendarEntry => self::calendarEntry($row, $terms),
            $row instanceof GroupMessage => [...GroupMessageSerializer::searchResult($row, $terms), 'group' => ['id' => $row->group->getKey(), 'name' => $row->group->name]],
            $row instanceof DirectMessage => ConversationMessageSerializer::searchResult($row, $viewer, $terms),
            default => HomeSerializer::activityEntry($row),
        };
    }

    /**
     * Days are Y-m-d and the time H:i as written ({@see CalendarSerializer}).
     *
     * @param  list<string>  $terms
     * @return array{id: int, title: string, day: string, time: string|null, start: string, repeats: string|null, place: string|null, excerpt: string|null, group: array{id: int, name: string, imageUrl: string|null}|null, author: array<string, mixed>|null}
     */
    private static function calendarEntry(GroupCalendarEntry $entry, array $terms): array
    {
        return [
            'id' => (int) $entry->getKey(),
            'title' => $entry->title,
            'day' => $entry->nearestDay(Carbon::now()->startOfDay()),
            'time' => $entry->start_time,
            'start' => $entry->start_date->format('Y-m-d'),
            'repeats' => $entry->repeats?->value,
            'place' => $entry->place,
            'excerpt' => $entry->note === null ? null : SearchExcerpt::of($entry->note, $terms),
            // Null where it is the viewer's own.
            'group' => $entry->group === null ? null : ['id' => $entry->group->getKey(), 'name' => $entry->group->name, 'imageUrl' => $entry->group->image?->thumbnailUrl(180, 180, square: true), 'color' => $entry->group->color?->value],
            'author' => $entry->group === null && $entry->member !== null ? MemberRefSerializer::ref($entry->member) : null,
        ];
    }
}
