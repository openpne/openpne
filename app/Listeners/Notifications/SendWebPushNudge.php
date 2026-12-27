<?php

declare(strict_types=1);

namespace App\Listeners\Notifications;

use App\Features\Notifications\Serializers\NotificationFeedSerializer;
use App\Models\Member;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\Push\WebPushConfig;
use App\Notifications\Push\WebPushNudge;
use App\Support\PushDelivery;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Everything past the two pure filters is wrapped: an escaping exception would skip the event's later
 * listeners and fail the delivery after its row is written, on `sync` along with whatever sent it.
 */
final class SendWebPushNudge
{
    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notifiable instanceof Member) {
            return;
        }

        $row = $event->response;
        assert($row instanceof DatabaseNotification);
        $member = $event->notifiable;
        // Not in the job's own afterCommit(), whose failure would escape push() and reach whoever commits.
        DB::afterCommit(fn () => $this->push($member, $row));
    }

    public function push(Member $member, DatabaseNotification $row): void
    {
        try {
            if (! WebPushConfig::configured() || ! $member->pushSubscriptions()->exists()) {
                return;
            }

            if ($member->pushDelivery() !== PushDelivery::Enabled) {
                return;
            }

            $member->notify(
                (new WebPushNudge($row->data, NotificationFeedSerializer::actorId($row)))->locale($member->locale ?? app()->getLocale()),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
