<?php

namespace App\Features\GroupEvent;

use App\Features\Group\GroupMembership;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\Member;

/**
 * OpenPNE 3's opCommunityEventAclBuilder extends opCommunityTopicAclBuilder with no overrides, so
 * events share the topic ACL semantics and the group's same two access columns. Every decision
 * flows through GroupMembership.
 */
class GroupEventAccess
{
    public static function canViewBoard(Group $group, Member $member): bool
    {
        if ($group->topic_read_access === TopicReadAccess::MembersOnly) {
            return GroupMembership::isMember($group, $member);
        }

        return true;
    }

    public static function canViewEvent(GroupEvent $event, Member $member): bool
    {
        return self::canViewBoard($event->group, $member);
    }

    /** The board's topic_post_authority, shared with topics (OpenPNE 3 topic_authority). */
    public static function canPostEvent(Group $group, Member $member): bool
    {
        if ($group->topic_post_authority === TopicPostAuthority::AdminsOnly) {
            return GroupMembership::isAdmin($group, $member);
        }

        return GroupMembership::isMember($group, $member);
    }

    /** The event of $group that a new one there may be made from: any that $member may read. $id is as the request sent it. */
    public static function copySource(Group $group, Member $member, mixed $id): ?GroupEvent
    {
        $id = filter_var($id, FILTER_VALIDATE_INT);
        $event = $id === false ? null : $group->events()->find($id)?->setRelation('group', $group);

        return $event !== null && self::canViewEvent($event, $member) ? $event : null;
    }

    /** The author may, but only while still a member (OpenPNE 3 isEditable checks membership first). */
    public static function canEditEvent(GroupEvent $event, Member $member): bool
    {
        $group = $event->group;

        if (! GroupMembership::isMember($group, $member)) {
            return false;
        }

        return $member->getKey() === $event->member_id
            || GroupMembership::isAdmin($group, $member);
    }

    /**
     * OpenPNE 3 let only the admin, not a sub-admin, delete another member's event
     * (docs/internals/group-boards.md, "Roles").
     */
    public static function canDeleteEvent(GroupEvent $event, Member $member): bool
    {
        // The owner of an AI account is not asked to be in the group themselves, where they have only the account take part.
        return self::canDeleteAsWriterOrManager($event, $member)
            || ($member->isOwnerOf($event->member) && self::canViewEvent($event, $member));
    }

    private static function canDeleteAsWriterOrManager(GroupEvent $event, Member $member): bool
    {
        $group = $event->group;

        if (! GroupMembership::isMember($group, $member)) {
            return false;
        }

        return $member->getKey() === $event->member_id
            || GroupMembership::canManage($group, $member);
    }

    public static function canComment(GroupEvent $event, Member $member): bool
    {
        return GroupMembership::isMember($event->group, $member);
    }

    /**
     * Same gate as commenting: OpenPNE 3 routes participation through the comment-create action,
     * which requires membership. Time and capacity limits are enforced when the toggle runs.
     */
    public static function canParticipate(GroupEvent $event, Member $member): bool
    {
        return GroupMembership::isMember($event->group, $member);
    }

    /** Its author may unless withdrawn, or whoever wrote or manages the event. The owner of an AI account takes back the account's words alone. */
    public static function canDeleteComment(GroupEventComment $comment, Member $member): bool
    {
        if ($comment->member_id !== null && $member->getKey() === $comment->member_id) {
            return true;
        }
        if ($member->isOwnerOf($comment->member) && self::canViewEvent($comment->event, $member)) {
            return true;
        }

        return self::canDeleteAsWriterOrManager($comment->event, $member);
    }
}
