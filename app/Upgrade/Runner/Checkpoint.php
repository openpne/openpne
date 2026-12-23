<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use App\Models\UpgradeState;
use Throwable;

/**
 * The state row a post-walk pass keeps under its key. The writes leave `metadata` alone, so a cursor
 * a stopped run saved there is still there for the resume. Whether running and completed commit with
 * the pass's own rows is the pass's to decide, by where it calls them.
 */
final class Checkpoint
{
    public static function isCompleted(string $key): bool
    {
        return UpgradeState::query()
            ->where('step_key', $key)
            ->where('status', UpgradeState::STATUS_COMPLETED)
            ->exists();
    }

    /** @param  array<string, mixed>  $values  further columns to write with it */
    public static function running(string $key, array $values = []): void
    {
        UpgradeState::updateOrCreate(['step_key' => $key], [
            'status' => UpgradeState::STATUS_RUNNING,
            'started_at' => now(),
            'finished_at' => null,
            'rows_affected' => null,
            'error' => null,
            ...$values,
        ]);
    }

    public static function completed(string $key, int $rows): void
    {
        UpgradeState::updateOrCreate(['step_key' => $key], [
            'status' => UpgradeState::STATUS_COMPLETED,
            'rows_affected' => $rows,
            'finished_at' => now(),
        ]);
    }

    /** Record and report the failure; a connection too broken to record it does not hide it. */
    public static function failed(string $key, Throwable $e, RunReport $report): void
    {
        $message = RunReport::failureMessage($e);

        rescue(static fn () => UpgradeState::updateOrCreate(['step_key' => $key], [
            'status' => UpgradeState::STATUS_FAILED,
            'error' => $message,
            'finished_at' => now(),
        ]));
        report($e);

        $report->failed($key, $message, $e);
    }
}
