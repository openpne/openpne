<?php

declare(strict_types=1);

namespace App\Features\Notifications;

use App\Features\Notifications\Queries\VisibleNotifications;
use App\Models\Member;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * The panel's whole list, not a page of it: OpenPNE 3 sliced its stored array to `op_notification_limit`
 * as it wrote.
 */
class NotificationCenterWindow
{
    public const LIMIT = 20;

    /** @return Collection<int, DatabaseNotification> */
    public function for(Member $viewer): Collection
    {
        // created_at is second-granular, so without the UUID tiebreak "the newest N" is not a defined
        // set and two opens of the panel could list different rows.
        return VisibleNotifications::newestFirst(VisibleNotifications::apply($viewer->notifications()))
            ->limit(self::LIMIT)
            ->get();
    }
}
