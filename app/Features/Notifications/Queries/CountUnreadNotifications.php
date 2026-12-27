<?php

namespace App\Features\Notifications\Queries;

use App\Models\Member;

/**
 * Driven by `read_at`, unlike the layer-1 counts (docs/internals/notifications.md, "The three
 * layers").
 */
class CountUnreadNotifications
{
    /** @param  list<class-string>  $without  kinds of row left out besides those of a unit switched off */
    public function __invoke(Member $viewer, array $without = []): int
    {
        return VisibleNotifications::apply($viewer->unreadNotifications(), $without)->count();
    }
}
