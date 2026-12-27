<?php

declare(strict_types=1);

namespace App\Features\Notifications;

use App\Http\Middleware\KeepPageForDevice;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Support\ReadOnlySite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The feed is an inbox, so a row is spent once the member has read what it announces
 * (docs/internals/notifications.md, "The three layers"). `data` is a TEXT column with no path
 * index, so the SQL narrows by `notifications_notifiable_unread_type_index` and the ids are
 * matched in PHP. A member who never opens the feed holds an unread row for every post made on the
 * site, so {@see markTargetsRead()} never holds them all at once.
 */
class ConsumeNotificationRows
{
    /** The keys are uuids, which bind one parameter each; SQLite before 3.32 takes 999 in one statement. */
    private const CHUNK = 500;

    /** Targets up to which the ids are also looked for in SQL; past it the row's text is searched too many times over. */
    private const SEARCHED_TARGETS = 50;

    public function markTargetsRead(int $memberId, NotificationTarget ...$targets): void
    {
        if ($targets === []) {
            return;
        }

        $wanted = [];
        $types = [];
        foreach ($targets as $target) {
            $wanted[$target->key()] = $target->id;
            foreach ($target->classes() as $class) {
                $types[$class] = true;
            }
        }

        // Only the keys leave the database whole; the rows come a chunk at a time.
        $keys = $this->unread($memberId, ...array_keys($types))
            ->tap(fn (Builder $query) => $this->mentioning($query, array_values($wanted)))
            ->toBase()
            ->pluck('id');

        $ids = [];
        foreach ($keys->chunk(self::CHUNK) as $chunk) {
            foreach (DatabaseNotification::query()->whereKey($chunk->all())->get(['id', 'data']) as $row) {
                $target = NotificationTarget::of($row);

                if ($target !== null && isset($wanted[$target->key()])) {
                    $ids[] = $row->getKey();
                }
            }
        }

        $this->markRead(...$ids);
    }

    /**
     * Naming no type asks for nothing.
     *
     * @return Collection<int, DatabaseNotification>
     */
    public function unreadRows(int $memberId, string ...$types): Collection
    {
        return $this->unread($memberId, ...$types)->get();
    }

    /** @return Builder<DatabaseNotification> */
    private function unread(int $memberId, string ...$types): Builder
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', (new Member)->getMorphClass())
            ->where('notifiable_id', $memberId)
            ->whereNull('read_at')
            ->whereIn('type', $types);
    }

    /**
     * Leaves out only rows that hold none of the ids anywhere, so a longer number or another field
     * may still come back and the match in PHP decides. A target of the reader's own page (id 0) is in no row.
     *
     * @param  Builder<DatabaseNotification>  $query
     * @param  list<int>  $ids
     */
    private function mentioning(Builder $query, array $ids): void
    {
        if (count($ids) > self::SEARCHED_TARGETS || in_array(0, $ids, true)) {
            return;
        }

        $query->where(function (Builder $any) use ($ids): void {
            foreach ($ids as $id) {
                $any->orWhere('data', 'like', '%'.$id.'%');
            }
        });
    }

    public function markRead(string ...$ids): void
    {
        if ($ids === [] || KeepPageForDevice::asked()) {
            return;
        }

        $now = now();
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            ReadOnlySite::skip(fn () => DatabaseNotification::query()->whereKey($chunk)->update(['read_at' => $now]));
        }
    }
}
