<?php

declare(strict_types=1);

namespace App\Features\Notifications;

use App\Features\Notifications\Queries\VisibleNotifications;
use App\Models\Member;

/** Every unread row the feed would show, not only the panel's window, so the badges match the Modern bell. */
class NotificationCenterCounts
{
    /** @return array<string, int> keyed by NotificationCenterCategory value */
    public function for(Member $viewer): array
    {
        $counts = array_fill_keys(array_column(NotificationCenterCategory::cases(), 'value'), 0);

        $byType = VisibleNotifications::apply($viewer->unreadNotifications())
            ->reorder()
            ->groupBy('type')
            ->selectRaw('type, count(*) as aggregate')
            ->pluck('aggregate', 'type');

        foreach ($byType as $type => $count) {
            $counts[NotificationCenterCategory::forType((string) $type)->value] += (int) $count;
        }

        return $counts;
    }
}
