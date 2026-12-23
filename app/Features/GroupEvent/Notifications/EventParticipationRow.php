<?php

declare(strict_types=1);

namespace App\Features\GroupEvent\Notifications;

use App\Models\GroupEvent;
use App\Models\Member;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;

/**
 * The author's one feed row per event, holding who joined and who canceled since they last read it
 * (docs/internals/notifications.md, "Event participation rows"). Every change of the roster must call one of
 * the two inside the transaction that holds the event's row lock, which is what keeps the row in step.
 */
final class EventParticipationRow
{
    /** @return DatabaseNotification|null the row when this change starts one, which is what is pushed to a device */
    public function tell(GroupEvent $event, Member $member, bool $joined): ?DatabaseNotification
    {
        $author = $event->member;
        if ($author === null) {
            return null;
        }

        $current = $this->current($event, $author);
        $standing = $current?->read_at === null ? $current : null;
        $news = EventParticipationNews::fromRow($standing->data ?? []);
        if ($standing !== null && $news->names((int) $member->getKey())) {
            $this->takeOut($standing, $member);

            return null;
        }

        if (! $author->wantsNotification(NotificationKind::GroupEventParticipation, NotificationChannel::Web)
            || ! (new EventParticipationNotification((int) $event->getKey(), (int) $member->getKey(), $joined))->isFor($author)) {
            return null;
        }

        $current?->delete();
        /** @var DatabaseNotification $row */
        $row = $author->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => EventParticipationNotification::class,
            'aggregate_key' => self::key((int) $event->getKey()),
            'data' => [
                'kind' => EventParticipationNotification::KIND,
                'event_id' => $event->getKey(),
                ...$news->with((int) $member->getKey(), $joined)->toRow(),
            ],
            'read_at' => null,
        ]);

        return $standing === null ? $row : null;
    }

    /** For a change the author is told of in another way, or not at all: what the row says of the member is out of date. */
    public function forget(GroupEvent $event, Member $member): void
    {
        $current = $event->member === null ? null : $this->current($event, $event->member);
        if ($current !== null && $current->read_at === null) {
            $this->takeOut($current, $member);
        }
    }

    /** @param  array<string, mixed>  $data  a row's data as it was when its push was queued */
    public static function stillTells(Member $author, array $data): bool
    {
        $newest = EventParticipationNews::fromRow($data)->newestId();
        $row = self::rows($author, (int) ($data['event_id'] ?? 0))->whereNull('read_at')->first();

        return $row !== null && $newest !== null && EventParticipationNews::fromRow($row->data)->names($newest);
    }

    private function takeOut(DatabaseNotification $row, Member $member): void
    {
        $news = EventParticipationNews::fromRow($row->data)->without((int) $member->getKey());
        if ($news->isEmpty()) {
            $row->delete();
        } else {
            $row->update(['data' => [...$row->data, ...$news->toRow()]]);
        }
    }

    /** Found first and locked by its id: a locking read that finds nothing would hold off the author's other notices. */
    private function current(GroupEvent $event, Member $author): ?DatabaseNotification
    {
        $id = self::rows($author, (int) $event->getKey())->value('id');

        return $id === null ? null : DatabaseNotification::query()->whereKey($id)->lockForUpdate()->first();
    }

    /** @return MorphMany<DatabaseNotification, Member> */
    private static function rows(Member $author, int $eventId): MorphMany
    {
        return $author->notifications()->where('aggregate_key', self::key($eventId));
    }

    private static function key(int $eventId): string
    {
        return 'event_participation:'.$eventId;
    }
}
