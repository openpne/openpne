<?php

declare(strict_types=1);

namespace App\Listeners\Notifications;

use App\Notifications\Push\PushPatience;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;
use Throwable;

/** Runs between two devices of one push: the transport sends each only once the previous report is handled, so nothing may escape. */
final class SettlePushTime
{
    public function __construct(private readonly PushPatience $patience) {}

    public function handle(NotificationSent|NotificationFailed $event): void
    {
        try {
            $this->patience->settle($event->subscription, $event->report->getResponse() !== null);
        } catch (Throwable $e) {
            rescue(static fn () => report($e), report: false);
        }
    }
}
