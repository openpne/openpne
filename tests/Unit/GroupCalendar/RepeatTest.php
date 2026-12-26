<?php

namespace Tests\Unit\GroupCalendar;

use App\Features\GroupCalendar\Repeat;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RepeatTest extends TestCase
{
    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    /** @param  list<string>  $expected */
    #[DataProvider('rhythms')]
    public function test_the_days_an_entry_comes_back_on(Repeat $repeat, string $first, string $from, string $to, array $expected): void
    {
        foreach (['UTC', 'Asia/Tokyo', 'America/New_York', 'America/Santiago'] as $zone) {
            date_default_timezone_set($zone);
            $this->assertSame($expected, $repeat->days(Carbon::parse($first), Carbon::parse($from), Carbon::parse($to)), $zone);
        }
    }

    /** @return array<string, array{Repeat, string, string, string, list<string>}> */
    public static function rhythms(): array
    {
        return [
            'every week, from its first day on' => [Repeat::Week, '2027-01-06', '2026-12-20', '2027-01-23', ['2027-01-06', '2027-01-13', '2027-01-20']],
            'every week, over a change of the clock' => [Repeat::Week, '2027-03-03', '2027-03-14', '2027-03-31', ['2027-03-17', '2027-03-24', '2027-03-31']],
            'from a day that begins at 01:00 in Santiago' => [Repeat::Week, '2026-09-06', '2026-09-06', '2026-09-20', ['2026-09-06', '2026-09-13', '2026-09-20']],
            'every other week, years on' => [Repeat::TwoWeeks, '2020-01-01', '2027-01-01', '2027-01-31', ['2027-01-06', '2027-01-20']],
            'the 31st' => [Repeat::MonthDay, '2027-01-31', '2027-02-01', '2027-05-01', ['2027-02-28', '2027-03-31', '2027-04-30']],
            'the 5th, from after it' => [Repeat::MonthDay, '2026-11-05', '2027-01-06', '2027-02-05', ['2027-02-05']],
            'the third Wednesday' => [Repeat::MonthWeekday, '2027-01-20', '2027-01-01', '2027-03-31', ['2027-01-20', '2027-02-17', '2027-03-17']],
            'the fourth Thursday, on the 28th' => [Repeat::MonthWeekday, '2027-01-28', '2027-01-01', '2027-04-30', ['2027-01-28', '2027-02-25', '2027-03-25', '2027-04-22']],
            'the last Friday' => [Repeat::MonthWeekday, '2027-01-29', '2027-01-01', '2027-04-30', ['2027-01-29', '2027-02-26', '2027-03-26', '2027-04-30']],
            'Feb 29' => [Repeat::Year, '2024-02-29', '2024-01-01', '2028-12-31', ['2024-02-29', '2025-02-28', '2026-02-28', '2027-02-28', '2028-02-29']],
            'before its first' => [Repeat::Year, '2027-02-01', '2026-01-01', '2026-12-31', []],
        ];
    }

    #[DataProvider('kinds')]
    public function test_a_window_far_off_holds_what_counting_from_the_first_day_finds(Repeat $repeat): void
    {
        foreach (['2027-01-01', '2027-01-30', '2027-01-31', '2028-02-29', '2027-08-25'] as $first) {
            $all = $repeat->days(Carbon::parse($first), Carbon::parse($first), Carbon::parse('2040-12-31'));
            foreach (['2027-02-28', '2031-03-01', '2039-12-15'] as $from) {
                $to = Carbon::parse($from)->addDays(41);
                $this->assertSame(
                    array_values(array_filter($all, fn (string $day): bool => $day >= $from && $day <= $to->format('Y-m-d'))),
                    $repeat->days(Carbon::parse($first), Carbon::parse($from), $to),
                    "{$first} seen from {$from}",
                );
            }
        }
    }

    /** @return array<string, array{Repeat}> */
    public static function kinds(): array
    {
        return array_combine(array_column(Repeat::cases(), 'value'), array_map(fn (Repeat $one): array => [$one], Repeat::cases()));
    }
}
