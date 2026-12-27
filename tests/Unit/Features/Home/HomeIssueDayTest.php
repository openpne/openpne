<?php

declare(strict_types=1);

namespace Tests\Unit\Features\Home;

use App\Features\Home\Data\HomeIssueDay;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class HomeIssueDayTest extends TestCase
{
    public function test_a_day_turns_over_at_six_on_the_clock_where_the_clocks_change_too(): void
    {
        // 2026-10-25 has 25 hours in Berlin, 2026-03-29 has 23.
        foreach (['2026-10-25', '2026-03-29', '2026-07-01'] as $date) {
            $day = CarbonImmutable::parse($date, 'Europe/Berlin');
            $window = HomeIssueDay::window($day);

            $this->assertSame("{$date} 06:00:00", $window->start->toDateTimeString());
            $this->assertSame($day->addDay()->toDateString().' 06:00:00', $window->end->toDateTimeString());
            $this->assertSame($date, HomeIssueDay::of($window->start)->toDateString());
            $this->assertSame($date, HomeIssueDay::of($window->end->subSecond())->toDateString());
            $this->assertSame($day->subDay()->toDateString(), HomeIssueDay::of($window->start->subSecond())->toDateString());
        }
    }
}
