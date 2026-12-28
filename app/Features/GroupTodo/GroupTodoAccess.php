<?php

declare(strict_types=1);

namespace App\Features\GroupTodo;

use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;

/**
 * A group's to-dos are for its members alone, also where the group lets everyone read: they say who has promised what.
 * They are the group's and not their author's, so every member may change, tick and delete any of them.
 * A member's own is for that member alone.
 */
final class GroupTodoAccess
{
    public static function canUse(Group $group, Member $member): bool
    {
        return GroupMembership::isMember($group, $member);
    }

    /** Nobody looks into an AI account's list, so what it kept there would be lost to the people it works for. */
    public static function canKeepOwn(Member $member): bool
    {
        return ! $member->isAiAccount();
    }

    public static function canUseTodo(Todo $todo, Member $member): bool
    {
        return $todo->list === null
            ? $todo->owner_id !== null && (int) $todo->owner_id === (int) $member->getKey()
            : self::canUse($todo->list->group, $member);
    }
}
