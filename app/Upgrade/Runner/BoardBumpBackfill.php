<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use App\Features\Group\BoardBumpedAt;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Post-walk pass settling every migrated topic's and event's `bumped_at` from its comments, once
 * they have landed. The step writes created_at as a placeholder because the comment rows do not
 * exist yet when the thread rows are inserted.
 */
final class BoardBumpBackfill implements Phase
{
    public const VERSION = '1';

    public const KEY = 'board_bump_backfill';

    /** @var array<string, array{class-string, string}> thread table => [model, comments table] */
    private const BOARDS = [
        'group_topics' => [GroupTopic::class, 'group_topic_comments'],
        'group_events' => [GroupEvent::class, 'group_event_comments'],
    ];

    public function plan(RunReport $report): void
    {
        $report->line("PLAN would settle every migrated topic's and event's bumped_at from its comments.");
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function checkpointKeys(array $targetTables, array $sourceTables): array
    {
        return self::boards($targetTables) === [] ? [] : [self::KEY];
    }

    /**
     * @param  list<string>  $targetTables
     * @return array<string, array{class-string, string}>
     */
    private static function boards(array $targetTables): array
    {
        return array_filter(self::BOARDS, fn (array $board, string $table) => in_array($table, $targetTables, true) && in_array($board[1], $targetTables, true), ARRAY_FILTER_USE_BOTH);
    }

    /** @param  list<string>  $targetTables  this run's step target tables (skip unless the run owns a board and its comments) */
    public function run(array $targetTables, RunReport $report): bool
    {
        $boards = self::boards($targetTables);
        if ($boards === []) {
            return true;
        }

        if (Checkpoint::isCompleted(self::KEY)) {
            $report->skipped(self::KEY, 'already completed');

            return true;
        }

        $report->started(self::KEY);

        try {
            Checkpoint::running(self::KEY);

            $updated = DB::transaction(function () use ($boards): int {
                $updated = 0;
                foreach ($boards as [$model]) {
                    $updated += BoardBumpedAt::settleAll($model);
                }

                Checkpoint::completed(self::KEY, $updated);

                return $updated;
            });
        } catch (Throwable $e) {
            Checkpoint::failed(self::KEY, $e, $report);

            return false;
        }

        $report->done(self::KEY, "{$updated} threads settled", $updated);

        return true;
    }
}
