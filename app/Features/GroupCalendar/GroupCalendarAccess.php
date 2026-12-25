<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use App\Features\GroupEvent\GroupEventAccess;
use App\Models\Group;
use App\Models\Member;

/**
 * The calendar shows the group's events, so it is read and written by whoever may read and post those.
 * An entry is the group's and not its author's: whoever may add one may change and delete any.
 */
final class GroupCalendarAccess
{
    public static function canView(Group $group, Member $member): bool
    {
        return GroupEventAccess::canViewBoard($group, $member);
    }

    public static function canWrite(Group $group, Member $member): bool
    {
        return GroupEventAccess::canPostEvent($group, $member);
    }
}
