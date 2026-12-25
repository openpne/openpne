<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Serializers;

use App\Features\GroupCalendar\CalendarWindow;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;

/** Days are Y-m-d and times H:i as written: an instant would move by the reader's own time zone. */
final class CalendarSerializer
{
    /** @return array{from: string, to: string, month: string|null, today: string} */
    public static function window(CalendarWindow $window): array
    {
        return [
            'from' => $window->from->format('Y-m-d'),
            'to' => $window->to->format('Y-m-d'),
            'month' => $window->month,
            'today' => now()->format('Y-m-d'),
        ];
    }

    /** @return array<string, mixed> */
    public static function entry(GroupCalendarEntry $entry): array
    {
        return [
            'id' => $entry->getKey(),
            'groupId' => $entry->group_id,
            'title' => $entry->title,
            'start' => $entry->start_date->format('Y-m-d'),
            'end' => $entry->end_date->format('Y-m-d'),
            'time' => $entry->start_time,
            'endTime' => $entry->end_time,
            'place' => $entry->place,
            'note' => $entry->note,
            'author' => $entry->member === null ? null : MemberRefSerializer::ref($entry->member),
            'editor' => $entry->editor === null ? null : MemberRefSerializer::ref($entry->editor),
        ];
    }

    /** @return array{id: int, groupId: int, title: string, start: string, time: string|null, place: string|null} */
    public static function event(GroupEvent $event): array
    {
        return [
            'id' => $event->getKey(),
            'groupId' => $event->group_id,
            'title' => $event->name,
            'start' => $event->open_date->format('Y-m-d'),
            'time' => $event->open_time,
            'place' => $event->area,
        ];
    }
}
