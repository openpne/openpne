<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use Illuminate\Support\Carbon;

/** How an entry comes back. The day it first stands on says the rest: which weekday, which day of the month. */
enum Repeat: string
{
    case Week = 'week';
    case TwoWeeks = 'two_weeks';
    /** The 20th; the 31st is the last day of a month without one. */
    case MonthDay = 'month_day';
    /** The third Wednesday; from the 29th on, the last. */
    case MonthWeekday = 'month_weekday';
    /** Feb 29 is Feb 28 in the other years. */
    case Year = 'year';

    /** The most days one time may last, so that it is over before the next. */
    public function longest(): int
    {
        return match ($this) {
            self::Week => 7,
            self::TwoWeeks => 14,
            self::MonthDay, self::MonthWeekday => 28,
            self::Year => 365,
        };
    }

    /** The most days from one time to the next. */
    public function furthest(): int
    {
        return match ($this) {
            self::Week => 7,
            self::TwoWeeks => 14,
            self::MonthDay => 31,
            self::MonthWeekday => 35,
            self::Year => 366,
        };
    }

    /**
     * The days from $from to $to on which it begins, both counted in, none before $first.
     *
     * @return list<string> Y-m-d
     */
    public function days(Carbon $first, Carbon $from, Carbon $to): array
    {
        // Counted in UTC, where every day begins at midnight: a clock that is put forward then has a day of 01:00.
        [$first, $from, $to] = array_map(fn (Carbon $day): Carbon => Carbon::parse($day->format('Y-m-d'), 'UTC'), [$first, $from, $to]);
        $from = $from->greaterThan($first) ? $from : $first;
        $days = [];
        for ($n = $this->stepsBefore($first, $from); ($day = $this->nth($first, $n))->lessThanOrEqualTo($to); $n++) {
            if ($day->greaterThanOrEqualTo($from)) {
                $days[] = $day->format('Y-m-d');
            }
        }

        return $days;
    }

    /** A number of steps whose day is not after $from, however far it is from $first. */
    private function stepsBefore(Carbon $first, Carbon $from): int
    {
        $months = ($from->year - $first->year) * 12 + $from->month - $first->month;

        return match ($this) {
            self::Week => intdiv((int) $first->diffInDays($from), 7),
            self::TwoWeeks => intdiv((int) $first->diffInDays($from), 14),
            self::MonthDay, self::MonthWeekday => max(0, $months - 1),
            self::Year => max(0, $from->year - $first->year - 1),
        };
    }

    private function nth(Carbon $first, int $n): Carbon
    {
        return match ($this) {
            self::Week => $first->copy()->addDays(7 * $n),
            self::TwoWeeks => $first->copy()->addDays(14 * $n),
            self::MonthDay => $first->copy()->addMonthsNoOverflow($n),
            self::MonthWeekday => $this->sameWeekday($first, $first->copy()->startOfMonth()->addMonths($n)),
            self::Year => $first->copy()->addYearsNoOverflow($n),
        };
    }

    private function sameWeekday(Carbon $first, Carbon $month): Carbon
    {
        $week = intdiv($first->day - 1, 7);
        if ($week === 4) {
            $last = $month->copy()->endOfMonth()->startOfDay();

            return $last->subDays(($last->dayOfWeek - $first->dayOfWeek + 7) % 7);
        }

        return $month->copy()->addDays(($first->dayOfWeek - $month->dayOfWeek + 7) % 7 + 7 * $week);
    }
}
