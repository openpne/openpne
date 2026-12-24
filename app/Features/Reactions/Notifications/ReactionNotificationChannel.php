<?php

declare(strict_types=1);

namespace App\Features\Reactions\Notifications;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use App\Models\Reaction;
use App\Notifications\FeatureNotificationMap;
use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * Keeps one row per recipient and content: a newer reaction replaces the row with a fresh unread one
 * (docs/internals/notifications.md, "Reaction rows").
 */
final class ReactionNotificationChannel
{
    private const ATTEMPTS = 3;

    public function send(Member $notifiable, ReactionReceivedNotification $notification): void
    {
        DB::transaction(function () use ($notifiable, $notification): void {
            // Must be the transaction's first statement: it orders every delivery to this recipient.
            $recipient = Member::query()->whereKey($notifiable->getKey())->lockForUpdate()->first();
            if ($recipient === null) {
                return;
            }

            // A locking read, so a mark-read committed after this transaction's snapshot is seen.
            $current = DatabaseNotification::query()
                ->where('notifiable_type', $recipient->getMorphClass())
                ->where('notifiable_id', $recipient->getKey())
                ->where('aggregate_key', $notification->aggregateKey())
                ->lockForUpdate()
                ->first();

            if ($current !== null && (int) ($current->data['reaction_id'] ?? 0) >= $notification->reactionId) {
                return;
            }

            $content = self::deliverable($recipient, $notification);
            if ($content === null) {
                return;
            }

            $current?->delete();

            $recipient->notifications()->create([
                'id' => $notification->id,
                'type' => $notification::class,
                'aggregate_key' => $notification->aggregateKey(),
                'data' => [
                    'kind' => ReactionReceivedNotification::KIND,
                    'reactable_type' => $notification->reactableType,
                    'reactable_id' => $notification->reactableId,
                    'reactor_id' => $notification->reactorId,
                    'reaction_id' => $notification->reactionId,
                    ...$content->targetIds,
                ],
                'read_at' => null,
            ]);
        }, self::ATTEMPTS);
    }

    /** Asked again when the row is written, so a check that passed before queueing decides nothing. */
    public static function deliverable(Member $recipient, ReactionReceivedNotification $notification): ?ReactedContent
    {
        if (! FeatureNotificationMap::enabled($notification::class)
            || $recipient->is_login_rejected
            || ! $recipient->wantsNotification(NotificationKind::ReactionReceived, NotificationChannel::Web)
            || ! Reaction::query()->whereKey($notification->reactionId)->exists()) {
            return null;
        }

        $reactor = Member::find($notification->reactorId);
        $content = ReactedContent::find($notification->reactableType, $notification->reactableId);

        if ($reactor === null || $content === null
            || $content->authorId !== (int) $recipient->getKey()
            || $reactor->is($recipient)
            || BlockLookup::hasAnyBlockBetween($recipient, $reactor)
            || ! $content->canView($recipient)
            || $content->isQuietedFor($recipient)) {
            return null;
        }

        return $content;
    }
}
