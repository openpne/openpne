<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Post-walk pass writing each migrated membership's talk read cursor as the tuple a join writes,
 * TalkReadCursor::snapshot()'s `(created_at DESC, id DESC)` pick, in one statement once the
 * messages have landed. A bulk initialization before any native write, not a forward-only
 * advance(): the tuple is a function of the migrated rows. A group with no message takes snapshot()'s
 * `(now, 0)` on the app's clock, since the column default is the database's.
 */
final class TalkReadCursorBackfill implements Phase
{
    public const VERSION = '2';

    private const KEY = 'talk_read_cursor_backfill';

    public function plan(RunReport $report): void
    {
        $report->line("PLAN would point every migrated group membership's talk read cursor at the group's latest migrated message, or at the time of the run where it has none.");
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function checkpointKeys(array $targetTables, array $sourceTables): array
    {
        return in_array('group_members', $targetTables, true) && in_array('group_messages', $targetTables, true) ? [self::KEY] : [];
    }

    /** @param  list<string>  $targetTables  this run's step target tables (skip unless the run owns both sides) */
    public function run(array $targetTables, RunReport $report): bool
    {
        if (! in_array('group_members', $targetTables, true) || ! in_array('group_messages', $targetTables, true)) {
            return true;
        }

        if (Checkpoint::isCompleted(self::KEY)) {
            $report->skipped(self::KEY, 'already completed');

            return true;
        }

        $report->started(self::KEY);

        try {
            Checkpoint::running(self::KEY);

            $updated = DB::transaction(function (): int {
                $updated = $this->backfill();

                Checkpoint::completed(self::KEY, $updated);

                return $updated;
            });
        } catch (Throwable $e) {
            Checkpoint::failed(self::KEY, $e, $report);

            return false;
        }

        $report->done(self::KEY, "{$updated} memberships changed", $updated);

        return true;
    }

    /** @return int memberships written */
    private function backfill(): int
    {
        // Ordered by the group as well, or MySQL sorts the group's whole talk again for each of its members
        // (docs/internals/ordering.md, "Correlated reads").
        $latest = static fn (string $column): string => "(SELECT `m`.`{$column}` FROM `group_messages` AS `m`"
            .' WHERE `m`.`group_id` = `group_members`.`group_id` ORDER BY `m`.`group_id` DESC, `m`.`created_at` DESC, `m`.`id` DESC LIMIT 1)';

        $silent = DB::update(
            'UPDATE `group_members` SET `talk_read_at` = ?, `talk_read_message_id` = 0'
            .' WHERE NOT EXISTS (SELECT 1 FROM `group_messages` AS `m` WHERE `m`.`group_id` = `group_members`.`group_id`)',
            [now()->format('Y-m-d H:i:s')],
        );

        return $silent + DB::update(
            'UPDATE `group_members` SET `talk_read_at` = '.$latest('created_at').', `talk_read_message_id` = '.$latest('id')
            .' WHERE EXISTS (SELECT 1 FROM `group_messages` AS `m` WHERE `m`.`group_id` = `group_members`.`group_id`)'
        );
    }
}
