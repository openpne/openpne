<?php

namespace App\Features\GroupTalk;

use App\Features\Group\GroupMembership;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * Posting follows membership alone; `topic_post_authority` is deliberately not consulted, so an
 * admins-only board does not silence the group's chat. Talk history applies no per-row filter —
 * neither the author's membership nor a block (docs/internals/group-talk.md, "History carries no
 * per-row filter").
 */
class GroupTalkAccess
{
    public static function canView(Group $group, Member $member): bool
    {
        if ($group->topic_read_access === TopicReadAccess::MembersOnly) {
            return GroupMembership::isMember($group, $member);
        }

        return true;
    }

    /**
     * The groups `canView` lets the member read, for a list over many of them.
     *
     * @param  Builder<Group>  $groups
     */
    public static function whereViewable(Builder $groups, Member $member): void
    {
        $groups->where(fn (Builder $either) => $either
            ->where('topic_read_access', '!=', TopicReadAccess::MembersOnly)
            ->orWhereIn('groups.id', GroupMember::query()->where('member_id', $member->getKey())->select('group_id')));
    }

    public static function canPost(Group $group, Member $member): bool
    {
        return GroupMembership::isMember($group, $member);
    }
}
