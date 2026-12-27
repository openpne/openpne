<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Database\SingleStatement;
use App\Database\StoredTime;
use App\Listeners\Notifications\SendWebPushNudge;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\Push\WebPushConfig;
use App\Queue\JobTable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sends one notification to an audience however large: the feed rows are written many at a time and
 * first, and only the members who get a push or a mail are then taken one by one
 * (docs/internals/notifications.md, "Broadcast fan-out").
 */
final class BroadcastFanout
{
    /** At seven columns a row, this many rows stay under the 999 bound parameters SQLite before 3.32 takes in one statement. */
    private const ROWS_PER_INSERT = 100;

    /** Read anew this often, so that a member who has seen the row by now is not nudged. */
    private const NUDGES_PER_READ = 100;

    public function __construct(private readonly SendWebPushNudge $push, private readonly int $chunk = 1000) {}

    /**
     * @param  Closure(): Builder<Member>  $audience  asked again for the mails, so it answers as of then
     * @param  Closure(EloquentCollection<int, Member>): (Closure(Member): list<string>)  $channels  reads the choices of one chunk, and answers with each member's channels
     * @param  Closure(list<string>): Notification  $notification
     * @param  (Closure(list<int>): void)|null  $written  told the members of each chunk whose rows were written
     */
    public function run(Closure $audience, Closure $channels, Closure $notification, ?Closure $written = null): void
    {
        $nudges = [];
        $mails = false;

        $this->walk($audience(), function (EloquentCollection $members) use ($channels, $notification, $written, &$nudges, &$mails): void {
            $channelsOf = $channels($members);
            $mails = $mails || $members->contains(fn (Member $member): bool => in_array('mail', $channelsOf($member), true));
            $told = $members->filter(fn (Member $member): bool => in_array('database', $channelsOf($member), true));
            $nudges += $this->writeRows($told, $notification(['database']));

            if ($written !== null && $told->isNotEmpty()) {
                $written(array_map(intval(...), $told->modelKeys()));
            }
        });

        $this->nudge($nudges);

        if (! $mails) {
            return;
        }

        $this->walk($audience(), function (EloquentCollection $members) use ($channels, $notification): void {
            $channelsOf = $channels($members);

            JobTable::commitTogether(function () use ($members, $channelsOf, $notification): void {
                foreach ($members as $member) {
                    if (in_array('mail', $channelsOf($member), true)) {
                        $member->notify($notification(['mail'])->locale($member->locale ?? (string) config('app.locale')));
                    }
                }
            });
        });
    }

    /** @param  Closure(EloquentCollection<int, Member>): void  $each */
    private function walk(Builder $audience, Closure $each): void
    {
        $audience->select('id', 'email', 'locale', 'owner_member_id')->chunkById($this->chunk, $each);
    }

    /**
     * What the `database` channel stores for each, in one statement for many members: written one by
     * one, 2,000 members held a PHP process for 20 seconds or more.
     *
     * @param  EloquentCollection<int, Member>  $members
     * @return array<string, int> row id => member id, of the members with a device to push to
     */
    private function writeRows(EloquentCollection $members, Notification $notification): array
    {
        $withDevices = $this->withDevices($members);
        $nudges = [];

        $now = StoredTime::format(now());

        foreach ($members->chunk(self::ROWS_PER_INSERT) as $some) {
            $rows = [];
            foreach ($some as $member) {
                $id = Str::uuid()->toString();
                $rows[] = [
                    'id' => $id,
                    'type' => $notification::class,
                    'notifiable_type' => $member->getMorphClass(),
                    'notifiable_id' => $member->getKey(),
                    'data' => json_encode($notification->toArray($member), JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (isset($withDevices[$member->getKey()])) {
                    $nudges[$id] = (int) $member->getKey();
                }
            }
            // Two broadcasts of one room delete and insert rows of the same members, and MySQL may refuse one as a deadlock.
            // Rows already there stay: the framework sends a statement again when its connection was lost before the answer.
            SingleStatement::redo(DB::connection(), fn (): int => DB::table('notifications')->upsert($rows, ['id'], ['id']));
        }

        return $nudges;
    }

    /**
     * @param  EloquentCollection<int, Member>  $members
     * @return array<int, mixed> keyed by member id
     */
    private function withDevices(EloquentCollection $members): array
    {
        if (! WebPushConfig::configured() || $members->isEmpty()) {
            return [];
        }

        return DB::table((new Member)->pushSubscriptions()->getRelated()->getTable())
            ->where('subscribable_type', (new Member)->getMorphClass())
            ->whereIntegerInRaw('subscribable_id', $members->modelKeys())
            ->distinct()
            ->pluck('subscribable_id')
            ->flip()
            ->all();
    }

    /** @param  array<string, int>  $nudges  row id => member id */
    private function nudge(array $nudges): void
    {
        foreach (array_chunk($nudges, self::NUDGES_PER_READ, preserve_keys: true) as $some) {
            $rows = DatabaseNotification::query()->whereKey(array_keys($some))->whereNull('read_at')->get()->keyBy('id');
            $members = Member::query()->whereIntegerInRaw('id', array_values($some))->get()->keyBy('id');

            JobTable::commitTogether(function () use ($some, $rows, $members): void {
                foreach ($some as $rowId => $memberId) {
                    if ($rows->has($rowId) && $members->has($memberId)) {
                        $this->push->push($members[$memberId], $rows[$rowId]);
                    }
                }
            });
        }
    }
}
