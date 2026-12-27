<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use App\Notifications\FeatureNotificationMap;

/**
 * shouldSend() is the only choke that holds: NotificationSender consults it immediately before each
 * channel send, queued or not, while via() runs at enqueue time (docs/internals/notifications.md,
 * "Gating flow").
 */
trait GatedByFeature
{
    /** What it tells of, or who did it, may be gone before a worker sends it. There is then nothing to tell, and no failed job to leave. */
    public bool $deleteWhenMissingModels = true;

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return FeatureNotificationMap::enabled(static::class);
    }
}
