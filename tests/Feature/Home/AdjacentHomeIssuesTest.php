<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\Home\Queries\AdjacentHomeIssues;
use App\Models\HomeIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdjacentHomeIssuesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * On SQLite the two forms sit side by side once a MySQL site has been copied over and kept
     * publishing; a raw comparison there made a `Y-m-d` issue its own previous one.
     */
    #[TestWith(['2026-12-08', null, '2026-12-09'])]
    #[TestWith(['2026-12-09', '2026-12-08', '2026-12-10'])]
    #[TestWith(['2026-12-10', '2026-12-09', '2026-12-11'])]
    #[TestWith(['2026-12-11', '2026-12-10', null])]
    public function test_neighbours_are_the_days_either_side_whichever_form_each_row_holds(string $day, ?string $previous, ?string $next): void
    {
        foreach (['2026-12-08', '2026-12-09 00:00:00', '2026-12-10', '2026-12-11 00:00:00'] as $number => $stored) {
            DB::table('home_issues')->insert([
                'number' => $number + 1,
                'issue_date' => $stored,
                'window_start' => '2026-12-01 06:00:00',
                'published_at' => '2026-12-01 06:00:00',
            ]);
        }

        $issue = HomeIssue::query()->whereDate('issue_date', $day)->sole();

        $adjacent = app(AdjacentHomeIssues::class)($issue);

        $this->assertSame($previous, $adjacent['previous']?->issue_date->toDateString());
        $this->assertSame($next, $adjacent['next']?->issue_date->toDateString());
    }
}
