<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Models\GroupEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** An event as an iCalendar (RFC 5545) file (docs/internals/group-boards.md, "Adding an event to a calendar"). */
final class EventCalendarFile
{
    /** An event has no end; a calendar draws an entry without one as a moment that is easy to miss. */
    private const int ASSUMED_HOURS = 1;

    /** Octets of a line, its break not counted. */
    private const int LINE_OCTETS = 75;

    /** Below the 255 bytes a file system allows a name, so a copy's " (1)" still fits. */
    private const int NAME_OCTETS = 200;

    public static function contents(GroupEvent $event, string $url): string
    {
        $note = Str::trim((string) $event->open_date_comment);
        $area = Str::trim((string) $event->area);

        $facts = [
            ...self::when($event),
            'SUMMARY:'.self::text($event->name),
            ...($area === '' ? [] : ['LOCATION:'.self::text($area)]),
            'DESCRIPTION:'.self::text($note === '' ? $url : $note."\n".$url),
            'URL:'.$url,
        ];
        // Named by its contents: adding it twice makes one entry, while an event changed since is a new
        // entry, where some calendars would drop an update of the one they hold without a word.
        $uid = 'event-'.$event->getKey().'-'.substr(hash('sha256', implode("\n", $facts)), 0, 16).'@'.parse_url($url, PHP_URL_HOST);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//OpenPNE//OpenPNE//EN',
            'BEGIN:VEVENT',
            'UID:'.$uid,
            'DTSTAMP:'.self::instant(CarbonImmutable::now()),
            ...$facts,
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode('', array_map(self::fold(...), $lines));
    }

    /**
     * Inline: Safari on an iPhone then shows the entry with a button to add it, and a browser that
     * cannot show it saves it under the same name.
     */
    public static function disposition(GroupEvent $event): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/', '-', mb_scrub($event->name, 'UTF-8'));
        $name = trim(mb_strcut($name, 0, self::NAME_OCTETS, 'UTF-8'), ' .-');
        $fallback = 'event-'.$event->getKey();

        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            ($name === '' ? $fallback : $name).'.ics',
            $fallback.'.ics',
        );
    }

    /** @return list<string> */
    private static function when(GroupEvent $event): array
    {
        $day = $event->open_date->format('Y-m-d');
        if ($event->open_time === null) {
            // The end of a whole-day entry is the first day after it.
            return [
                'DTSTART;VALUE=DATE:'.CarbonImmutable::parse($day)->format('Ymd'),
                'DTEND;VALUE=DATE:'.CarbonImmutable::parse($day)->addDay()->format('Ymd'),
            ];
        }
        $start = CarbonImmutable::parse($day.' '.$event->open_time);

        return ['DTSTART:'.self::instant($start), 'DTEND:'.self::instant($start->addHours(self::ASSUMED_HOURS))];
    }

    /** In UTC, which needs no description of the site's timezone in the file. */
    private static function instant(CarbonImmutable $at): string
    {
        return $at->utc()->format('Ymd\THis\Z');
    }

    private static function text(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', str_replace(["\r\n", "\r"], "\n", mb_scrub($value, 'UTF-8')));

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    /** Breaks a long line between characters, never inside one. */
    private static function fold(string $line): string
    {
        $folded = '';
        // A continued line starts with the space that marks it, which counts.
        for ($room = self::LINE_OCTETS; strlen($line) > $room; $room = self::LINE_OCTETS - 1) {
            $head = mb_strcut($line, 0, $room, 'UTF-8');
            $folded .= $head."\r\n ";
            $line = substr($line, strlen($head));
        }

        return $folded.$line."\r\n";
    }
}
