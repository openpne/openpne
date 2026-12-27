<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

use App\Features\GroupEvent\GroupEventAccess;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\Member;

/**
 * The calendar shows the group's events, so it is read and written by whoever may read and post those.
 * An entry is the group's and not its author's: whoever may add one may change and delete any.
 * A member's own entry is for that member alone.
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

    /** Nobody looks into an AI account's calendar, so what it kept there would be lost to the people it works for. */
    public static function canKeepOwn(Member $member): bool
    {
        return ! $member->isAiAccount();
    }

    public static function canViewEntry(GroupCalendarEntry $entry, Member $member): bool
    {
        return $entry->group === null ? self::isOwn($entry, $member) : self::canView($entry->group, $member);
    }

    public static function canChangeEntry(GroupCalendarEntry $entry, Member $member): bool
    {
        return $entry->group === null ? self::isOwn($entry, $member) : self::canWrite($entry->group, $member);
    }

    private static function isOwn(GroupCalendarEntry $entry, Member $member): bool
    {
        return $entry->owner_id !== null && (int) $entry->owner_id === (int) $member->getKey();
    }
}
