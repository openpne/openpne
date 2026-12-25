<?php

declare(strict_types=1);

namespace App\Support;

use App\Database\StoredTime;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Every post open to all members writes a `notifications` row for each of them, so old rows go
 * (docs/internals/notifications.md, "How long a row is kept").
 *
 * No index leads with a date, so the whole table is walked by its key, a short read at a time that
 * locks nothing. The walk begins at a random key: the keys are random uuids, so a run cut short by
 * its time limit leaves no part of the table that is never reached.
 */
final class PruneNotifications
{
    public const READ_DAYS = 90;

    public const UNREAD_DAYS = 180;

    private const STEP = 5000;

    /** SQLite before 3.32 takes 999 parameters in one statement. */
    private const CHUNK = 500;

    /**
     * @param  float|null  $seconds  after which no further step is begun; null for the whole table
     * @return array{removed: int, finished: bool} whether the whole table was walked
     */
    public static function run(?float $seconds = null): array
    {
        $deadline = $seconds === null ? null : microtime(true) + $seconds;
        $start = (string) Str::uuid();
        $readBefore = StoredTime::format(now()->subDays(self::READ_DAYS));
        $unreadBefore = StoredTime::format(now()->subDays(self::UNREAD_DAYS));
        $isOld = fn (stdClass $row): bool => $row->read_at === null
            ? $row->created_at !== null && $row->created_at < $unreadBefore
            : $row->read_at < $readBefore;
        // Asked again by the delete: the member may have read the row since it was looked at.
        $old = fn (Builder $query): Builder => $query->where('read_at', '<', $readBefore)
            ->orWhere(fn (Builder $unread): Builder => $unread->whereNull('read_at')->where('created_at', '<', $unreadBefore));

        $removed = 0;
        foreach ([[$start, null], ['', $start]] as [$after, $until]) {
            do {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return ['removed' => $removed, 'finished' => false];
                }

                $rows = DB::table('notifications')
                    ->where('id', '>', $after)
                    ->when($until !== null, fn ($query) => $query->where('id', '<=', $until))
                    ->orderBy('id')
                    ->limit(self::STEP)
                    ->get(['id', 'read_at', 'created_at']);

                $removed += self::delete($rows->filter($isOld)->pluck('id')->all(), $old);
                $after = (string) $rows->last()?->id;
            } while ($rows->count() === self::STEP);
        }

        return ['removed' => $removed, 'finished' => true];
    }

    /**
     * @param  list<string>  $ids
     * @param  Closure(Builder): Builder  $old
     */
    private static function delete(array $ids, Closure $old): int
    {
        $removed = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            // Retried on deadlock: marking a member's rows read locks them in the order of another index.
            $removed += DB::transaction(fn (): int => DB::table('notifications')->whereIn('id', $chunk)->where($old)->delete(), attempts: 3);
        }

        return $removed;
    }
}
