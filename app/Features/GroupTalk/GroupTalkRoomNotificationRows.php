<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

use App\Database\SingleStatement;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\GroupTalk\GroupTalkMessagePostedNotification;
use App\Support\ReadOnlySite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `data` is a TEXT column, so the SQL narrows by the member and the type and the group is matched in PHP. `markRead()` runs in a request, and inside the posting transaction,
 * so it reads only unread rows; `keepNewest()` needs the read ones too and runs in the queued job.
 */
class GroupTalkRoomNotificationRows
{
    /** The keys are uuids, which bind one parameter each; SQLite before 3.32 takes 999 in one statement. */
    private const DELETE_CHUNK = 500;

    /** @return Collection<int, DatabaseNotification> the member's rows for this room */
    public function rowsFor(int $memberId, int $groupId, bool $unreadOnly = false): Collection
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', (new Member)->getMorphClass())
            ->where('notifiable_id', $memberId)
            ->when($unreadOnly, static fn ($query) => $query->whereNull('read_at'))
            ->where('type', GroupTalkMessagePostedNotification::class)
            ->get()
            ->filter(static fn (DatabaseNotification $row): bool => (int) ($row->data['group_id'] ?? 0) === $groupId)
            ->values();
    }

    /**
     * Run after the new rows are written, so a failure here can never leave a member with nothing. The
     * rank is read off the rows alone, so racing deliveries all spare the same one
     * (docs/internals/group-talk.md, "What talk notifies").
     *
     * @param  list<int>  $memberIds
     */
    public function keepNewest(array $memberIds, int $groupId): void
    {
        $newest = [];
        $older = [];

        // The one index that holds the type; without it every row these members ever got is fetched to look.
        $rows = DB::table('notifications')
            ->forceIndex('notifications_notifiable_unread_type_index')
            ->where('notifiable_type', (new Member)->getMorphClass())
            ->whereIntegerInRaw('notifiable_id', $memberIds)
            ->where('type', GroupTalkMessagePostedNotification::class)
            ->get(['id', 'notifiable_id', 'data']);

        foreach ($rows as $row) {
            $data = json_decode((string) $row->data, true);
            if ((int) ($data['group_id'] ?? 0) !== $groupId) {
                continue;
            }

            $memberId = (int) $row->notifiable_id;
            $rank = [(int) ($data['message_id'] ?? 0), (string) $row->id];
            $held = $newest[$memberId] ?? null;
            if ($held !== null) {
                $older[] = min($held, $rank)[1];
            }
            $newest[$memberId] = $held === null ? $rank : max($held, $rank);
        }

        // In one order, so that two messages of a room announced at once do not wait for each other's rows.
        sort($older);
        foreach (array_chunk($older, self::DELETE_CHUNK) as $ids) {
            SingleStatement::redo(DB::connection(), fn (): int => DB::table('notifications')->whereIn('id', $ids)->delete());
        }
    }

    /**
     * Marks the rows of a message just announced for whoever read the room, or left it, while they were being
     * written: `markRead()` ran for them when there was no row to mark yet.
     *
     * @param  list<int>  $memberIds
     */
    public function markReadIfSeen(array $memberIds, GroupMessage $message): void
    {
        $behind = TalkReadCursor::behind((int) $message->group_id, CarbonImmutable::instance($message->created_at), (int) $message->getKey())
            ->whereIntegerInRaw('member_id', $memberIds)
            ->pluck('member_id')
            ->map(intval(...))
            ->all();

        foreach (array_diff($memberIds, $behind) as $memberId) {
            $ids = $this->rowsFor($memberId, (int) $message->group_id, unreadOnly: true)
                ->filter(static fn (DatabaseNotification $row): bool => (int) ($row->data['message_id'] ?? 0) === (int) $message->getKey())
                ->pluck('id')
                ->all();

            if ($ids !== []) {
                ReadOnlySite::skip(fn () => DatabaseNotification::query()->whereKey($ids)->update(['read_at' => now()]));
            }
        }
    }

    public function markRead(int $memberId, int $groupId): void
    {
        $ids = $this->rowsFor($memberId, $groupId, unreadOnly: true)
            ->map(static fn (DatabaseNotification $row): string => $row->getKey())
            ->all();

        if ($ids !== []) {
            ReadOnlySite::skip(fn () => DatabaseNotification::query()->whereKey($ids)->update(['read_at' => now()]));
        }
    }
}
