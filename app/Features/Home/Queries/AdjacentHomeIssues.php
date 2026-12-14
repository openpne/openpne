<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Models\HomeIssue;

/**
 * The issues either side of one, by `issue_date` and not by number: the day is what a reader moves
 * through, and a repair that renumbers the archive must not reorder it. The column is unique, so
 * each neighbour is settled without a tiebreak.
 */
final class AdjacentHomeIssues
{
    /** @return array{previous: ?HomeIssue, next: ?HomeIssue} */
    public function __invoke(HomeIssue $issue): array
    {
        $day = $issue->issue_date->toDateString();

        // A SQLite site copied before the copy normalised dates holds `Y-m-d` and `Y-m-d H:i:s` side by side, which only `whereDate` compares as days.
        return [
            'previous' => HomeIssue::query()
                ->whereDate('issue_date', '<', $day)
                ->orderByDesc('issue_date')
                ->first(),
            'next' => HomeIssue::query()
                ->whereDate('issue_date', '>', $day)
                ->orderBy('issue_date')
                ->first(),
        ];
    }
}
