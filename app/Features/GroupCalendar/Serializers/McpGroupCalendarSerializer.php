<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Serializers;

use App\Features\Group\Serializers\McpBoardSerializer;
use App\Features\GroupCalendar\CalendarWindow;
use App\Features\GroupEvent\OwnEventParts;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Days are Y-m-d and times H:i as written, on the site's clock, never instants. */
final class McpGroupCalendarSerializer
{
    /** How many of the times still to come one entry names. */
    public const COMING = 5;

    /**
     * @param  Collection<int, GroupCalendarEntry>  $entries
     * @param  array<int, list<string>>  $days  by the entry's id
     * @param  Collection<int, GroupEvent>  $events
     * @param  array<int, 'in'|'waiting'>  $parts  {@see OwnEventParts}
     * @return array{from: string, to: string, today: string, note: string|null, timezone: string, entries: list<array<string, mixed>>, events: list<array<string, mixed>>}
     */
    public static function window(CalendarWindow $window, Collection $entries, array $days, Collection $events, array $parts): array
    {
        return [
            'from' => $window->from->format('Y-m-d'),
            'to' => $window->to->format('Y-m-d'),
            'today' => now()->format('Y-m-d'),
            'note' => self::over($window->from, $window->to, 'call again with from=%s and to=%s'),
            'timezone' => config('app.timezone'),
            'entries' => $entries->toBase()
                ->map(fn (GroupCalendarEntry $entry): array => [
                    ...self::line($entry),
                    'days' => $days[$entry->getKey()],
                    // Up to 2,000 characters, on every one of hundreds.
                    'note' => $entry->note === null ? null : BodyRenderer::excerpt($entry->note, BodyFormat::Plain),
                ])
                ->sortBy([fn (array $a, array $b): int => [$a['days'][0], $a['startTime'] ?? '', $a['entryId']] <=> [$b['days'][0], $b['startTime'] ?? '', $b['entryId']]])
                ->values()->all(),
            'events' => $events->toBase()->map(fn (GroupEvent $event): array => [
                'eventId' => (int) $event->getKey(),
                'groupId' => (int) $event->group_id,
                'title' => $event->name,
                'date' => $event->open_date->format('Y-m-d'),
                'startTime' => $event->open_time,
                'place' => self::shortened($event->area),
                'participating' => ($parts[$event->getKey()] ?? null) === 'in',
                'waiting' => ($parts[$event->getKey()] ?? null) === 'waiting',
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function entry(GroupCalendarEntry $entry): array
    {
        $today = Carbon::now()->startOfDay();
        $from = $entry->start_date->greaterThan($today) ? $entry->start_date : $today;
        $editor = $entry->editor;

        return [
            ...self::line($entry),
            'note' => $entry->note,
            'timezone' => config('app.timezone'),
            'skippedDays' => array_values($entry->skipped_days ?? []),
            'comingDays' => array_slice($entry->daysWithin($from, $from->copy()->addDays($entry->daysOf(self::COMING + count($entry->skipped_days ?? [])))), 0, self::COMING),
            'talkMessageId' => $entry->group_message_id === null ? null : (int) $entry->group_message_id,
            ...McpBoardSerializer::author($entry->member),
            'editorId' => $editor?->getKey(),
            'editorName' => $editor?->name,
            'editorIsAi' => $editor?->isAiAccount(),
        ];
    }

    /** @return array<string, mixed> */
    private static function line(GroupCalendarEntry $entry): array
    {
        return [
            'entryId' => (int) $entry->getKey(),
            'groupId' => $entry->group_id === null ? null : (int) $entry->group_id,
            'title' => $entry->title,
            'date' => $entry->start_date->format('Y-m-d'),
            'endDate' => $entry->end_date->format('Y-m-d'),
            'startTime' => $entry->start_time,
            'endTime' => $entry->end_time,
            'place' => $entry->place,
            'repeats' => $entry->repeats?->value,
            'repeatsUntil' => $entry->repeats_until?->format('Y-m-d'),
            'color' => $entry->color?->value,
        ];
    }

    /**
     * Of days that are over, that they are, and which call reads or writes them a year on where those come sooner than the past
     * ones went: a small AI puts "7 January" in the year that is ending. Whether the past was meant is left to the caller.
     *
     * @param  string|null  $then  with a %s for the first day and one for the last
     */
    public static function over(Carbon $from, Carbon $to, ?string $then): ?string
    {
        $today = now()->startOfDay();
        if ($to->greaterThanOrEqualTo($today)) {
            return null;
        }
        [$first, $last] = [$from->copy()->addYear(), $to->copy()->addYear()];
        // 29 February has no such day.
        $same = $first->day === $from->day && $last->day === $to->day;

        return 'These days are over: today is '.$today->format('Y-m-d').'.'
            .($then !== null && $same && $last->greaterThanOrEqualTo($today) && $today->diffInDays($first) < $to->diffInDays($today)
                ? ' If the coming ones were meant, '.sprintf($then, $first->format('Y-m-d'), $last->format('Y-m-d')).'.'
                : '');
    }

    private static function shortened(?string $text): ?string
    {
        return $text === null || $text === '' ? null : BodyRenderer::excerpt($text, BodyFormat::Plain);
    }

    /** @return array<string, Type> */
    public static function windowSchema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->required(),
            'to' => $schema->string()->required(),
            'today' => $schema->string()->required()->description('The day it is on the site\'s clock.'),
            'note' => $schema->string()->nullable()->required()->description('Where all of these days are over: that they are.'),
            'timezone' => $schema->string()->required()->description('The zone the days and times are in.'),
            'entries' => $schema->array()->required()->description('By the first of the days they begin on.')->items($schema->object([
                ...self::lineSchema($schema),
                'days' => $schema->array()->items($schema->string())->required()
                    ->description('The days it begins on from from to to. One of several days may have begun before from and still be on; it runs as many days as date to endDate.'),
                'note' => $schema->string()->nullable()->required()->description('Its opening; read-calendar-entry has the whole.'),
            ])),
            'events' => $schema->array()->required()->description('The groups\' events on these days, which read-event shows. They are changed with edit-event, not here.')->items($schema->object([
                'eventId' => $schema->integer()->required(),
                'groupId' => $schema->integer()->required(),
                'title' => $schema->string()->required(),
                'date' => $schema->string()->required(),
                'startTime' => $schema->string()->nullable()->required(),
                'place' => $schema->string()->nullable()->required(),
                'participating' => $schema->boolean()->required()->description('Whether you take part.'),
                'waiting' => $schema->boolean()->required()->description('Whether you are on its waiting list.'),
            ])),
        ];
    }

    public static function entrySchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            ...self::lineSchema($schema),
            'note' => $schema->string()->nullable()->required(),
            'timezone' => $schema->string()->required(),
            'skippedDays' => $schema->array()->items($schema->string())->required()->description('The days taken out of an entry that repeats.'),
            'comingDays' => $schema->array()->items($schema->string())->required()
                ->description('The next days it begins on, today counted in; at most '.self::COMING.'.'),
            'talkMessageId' => $schema->integer()->nullable()->required()->description('The talk message it was made from.'),
            ...McpBoardSerializer::authorSchema($schema),
            'editorId' => $schema->integer()->nullable()->required()->description('Who changed it last; null while nobody has, or once they have withdrawn.'),
            'editorName' => $schema->string()->nullable()->required(),
            'editorIsAi' => $schema->boolean()->nullable()->required(),
        ]);
    }

    /** @return array<string, Type> */
    private static function lineSchema(JsonSchema $schema): array
    {
        return [
            'entryId' => $schema->integer()->required(),
            'groupId' => $schema->integer()->nullable()->required()->description('Null for an entry of your own, which nobody else sees.'),
            'title' => $schema->string()->required(),
            'date' => $schema->string()->required()->description('Its day, or the first of several; of an entry that repeats, those of its first time.'),
            'endDate' => $schema->string()->required(),
            'startTime' => $schema->string()->nullable()->required()->description('Null for the whole day.'),
            'endTime' => $schema->string()->nullable()->required(),
            'place' => $schema->string()->nullable()->required(),
            'repeats' => $schema->string()->nullable()->required()->description('week, two_weeks, month_day, month_weekday or year; null for once.'),
            'repeatsUntil' => $schema->string()->nullable()->required(),
            'color' => $schema->string()->nullable()->required()->description('The color picked for it; null for that of its group, or gray for an entry of your own.'),
        ];
    }
}
