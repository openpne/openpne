<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use Illuminate\Support\Carbon;

/** The whole weeks, from a Sunday to a Saturday, that one screen of the calendar shows. */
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
    ) {}

    /**
     * The month asked for. Without one, the weeks from this one on and not this month: at the end of a
     * month its table is nearly all days gone by. $month is as the request sent it.
     */
    public static function of(mixed $month): self
    {
        if (is_string($month) && preg_match('/\A(?:19|20|21)\d{2}-(?:0[1-9]|1[0-2])\z/', $month) === 1) {
            $first = Carbon::parse("{$month}-01")->startOfDay();

            return new self($first->copy()->startOfWeek(Carbon::SUNDAY), $first->copy()->endOfMonth()->endOfWeek(Carbon::SATURDAY)->startOfDay(), $month);
        }

        $from = Carbon::now()->startOfWeek(Carbon::SUNDAY);

        return new self($from, $from->copy()->addDays(self::WEEKS_AHEAD * 7 - 1), null);
    }
}
