<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;

class DeleteCalendarEntry
{
    public function __invoke(Member $actor, GroupCalendarEntry $entry): void
    {
        if (! GroupCalendarAccess::canWrite($entry->group, $actor)) {
            throw new AuthorizationException;
        }

        $entry->delete();
    }
}
