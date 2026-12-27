<?php

declare(strict_types=1);

namespace App\Features\GroupTools;

use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\GroupTool;
use App\Models\Member;

/**
 * Members of the group alone, also where its boards are open to every member of the site: a tool is handed the names of
 * the group's members, and a program is met by those who chose to be with the person who placed it.
 */
final class GroupToolAccess
{
    public static function canUse(Group $group, Member $member): bool
    {
        return $group->tool_placement !== ToolPlacement::Nobody && GroupMembership::isMember($group, $member);
    }

    /** An AI account may not: what it reads can hold orders from others, and a tool runs in everybody's browser. */
    public static function canPlace(Group $group, Member $member): bool
    {
        return ! $member->isAiAccount() && match ($group->tool_placement) {
            ToolPlacement::Members => GroupMembership::isMember($group, $member),
            ToolPlacement::Managers => GroupMembership::canManage($group, $member),
            ToolPlacement::Nobody => false,
        };
    }

    /** Whoever placed it while they may still place one, and those who manage the group, who may have to look after what a withdrawn member left. */
    public static function canChange(GroupTool $tool, Member $member): bool
    {
        return self::canPlace($tool->group, $member)
            && ($tool->member_id === $member->getKey() || GroupMembership::canManage($tool->group, $member));
    }

    /** A member no longer allowed to place one may still take their own away. */
    public static function canDelete(GroupTool $tool, Member $member): bool
    {
        return self::canUse($tool->group, $member)
            && ($tool->member_id === $member->getKey() || GroupMembership::canManage($tool->group, $member));
    }
}
