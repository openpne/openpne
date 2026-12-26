<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use Illuminate\Support\Carbon;

/** The days that are asked for: on the screens whole weeks, from a Sunday to a Saturday. */
final readonly class CalendarWindow
{
    /** About the height of a month's table. */
    private const WEEKS_AHEAD = 5;

    /** The days a month can be turned to: an entry beyond them would be out of everybody's reach. */
    public const FIRST_DAY = '1900-01-01';

    public const LAST_DAY = '2199-12-31';

    private function __construct(
        public Carbon $from,
        public Carbon $to,
        /** Y-m, or null for the weeks from this one on. */
        public ?string $month,
        /** The day that a link to one entry opens on. */
        public ?string $day = null,
    ) {}

    /**
     * The month asked for. Without one, the weeks from this one on and not this month: at the end of a
     * month its table is nearly all days gone by. A day asked for is shown in its month. Both are as the
     * request sent them.
     */
    public static function of(mixed $month, mixed $day = null): self
    {
        $day = is_string($day) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1]) ? $day : null;
        $month = $day === null ? $month : substr($day, 0, 7);
        if (is_string($month) && preg_match('/\A(?:19|20|21)\d{2}-(?:0[1-9]|1[0-2])\z/', $month) === 1) {
            $first = Carbon::parse("{$month}-01")->startOfDay();

            return new self($first->copy()->startOfWeek(Carbon::SUNDAY), $first->copy()->endOfMonth()->endOfWeek(Carbon::SATURDAY)->startOfDay(), $month, $day);
        }

        return self::fromThisWeek();
    }

    /** From today, for a page that names only what comes next. */
    public static function ahead(int $days): self
    {
        $today = Carbon::now()->startOfDay();

        return new self($today, $today->copy()->addDays($days), null);
    }

    public static function between(Carbon $from, Carbon $to): self
    {
        return new self($from, $to, null);
    }

    private static function fromThisWeek(): self
    {
        $from = Carbon::now()->startOfWeek(Carbon::SUNDAY);

        return new self($from, $from->copy()->addDays(self::WEEKS_AHEAD * 7 - 1), null);
    }
}
