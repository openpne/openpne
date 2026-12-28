<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Serializers;

use App\Features\GroupCalendar\CalendarWindow;
use App\Features\GroupEvent\OwnEventParts;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use Illuminate\Support\Collection;

/** Days are Y-m-d and times H:i as written: an instant would move by the reader's own time zone. */
final class CalendarSerializer
{
    /** @return array{from: string, to: string, month: string|null, day: string|null, today: string} */
    public static function window(CalendarWindow $window): array
    {
        return [
            'from' => $window->from->format('Y-m-d'),
            'to' => $window->to->format('Y-m-d'),
            'month' => $window->month,
            'day' => $window->day,
            'today' => now()->format('Y-m-d'),
        ];
    }

    /**
     * @param  array{entries: Collection<int, GroupCalendarEntry>, days: array<int, list<string>>, events: Collection<int, GroupEvent>, cut: bool}  $items
     * @param  array<int, 'in'|'waiting'>  $parts  {@see OwnEventParts}
     * @return array{entries: list<array<string, mixed>>, events: list<array<string, mixed>>}
     */
    public static function items(array $items, array $parts): array
    {
        return [
            'entries' => $items['entries']->map(fn (GroupCalendarEntry $entry): array => self::entry($entry, $items['days'][$entry->getKey()]))->values()->all(),
            'events' => $items['events']->map(fn (GroupEvent $event): array => self::event($event, $parts[$event->getKey()] ?? null))->values()->all(),
        ];
    }

    /**
     * @param  list<string>  $days  those of the days shown that it begins on
     * @return array<string, mixed>
     */
    public static function entry(GroupCalendarEntry $entry, array $days): array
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
            'repeats' => $entry->repeats?->value,
            'until' => $entry->repeats_until?->format('Y-m-d'),
            'color' => $entry->color?->value,
            'days' => $days,
            'author' => $entry->member === null ? null : MemberRefSerializer::ref($entry->member),
            'editor' => $entry->editor === null ? null : MemberRefSerializer::ref($entry->editor),
        ];
    }

    /** @return array{id: int, groupId: int, title: string, start: string, time: string|null, place: string|null, part: 'in'|'waiting'|null} */
    public static function event(GroupEvent $event, ?string $part): array
    {
        return [
            'id' => $event->getKey(),
            'groupId' => $event->group_id,
            'title' => $event->name,
            'start' => $event->open_date->format('Y-m-d'),
            'time' => $event->open_time,
            'place' => $event->area,
            'part' => $part,
        ];
    }
}
