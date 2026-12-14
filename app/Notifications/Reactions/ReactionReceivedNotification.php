<?php

declare(strict_types=1);

namespace App\Notifications\Reactions;

use App\Features\Reactions\Notifications\ReactionNotificationChannel;
use App\Models\Member;
use App\Notifications\Concerns\GatedByFeature;
use App\Notifications\FeatureNotification;
use App\Notifications\RequiresFeatures;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Carries ids only, so a reaction withdrawn or content deleted before delivery is a check that fails rather
 * than a model that cannot be restored; the row is written by ReactionNotificationChannel, one per
 * recipient and content (docs/internals/notifications.md, "Reaction rows").
 */
abstract class ReactionReceivedNotification extends Notification implements FeatureNotification, RequiresFeatures, ShouldQueue
{
    use GatedByFeature;
    use Queueable;

    public const KIND = 'reaction_received';

    /** A recipient who withdrew before delivery takes the notification with them: the queued job cannot restore the serialized Member. */
    public bool $deleteWhenMissingModels = true;

    final public function __construct(
        public readonly int $reactionId,
        public readonly string $reactableType,
        public readonly int $reactableId,
        public readonly int $reactorId,
    ) {}

    public static function alsoRequires(): array
    {
        return [Feature::Reactions];
    }

    /** @return list<string> */
    public function via(Member $notifiable): array
    {
        return $notifiable->wantsNotification(NotificationKind::ReactionReceived, NotificationChannel::Web)
            ? [ReactionNotificationChannel::class]
            : [];
    }

    public function aggregateKey(): string
    {
        return 'reaction:'.$this->reactableType.':'.$this->reactableId;
    }
}
