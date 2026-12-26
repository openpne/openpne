<?php

namespace App\Features\GroupTopic;

use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;

/**
 * Ports OpenPNE 3's opCommunityTopicAclBuilder + opIsCreatableCommunityTopicBehavior. Every
 * decision flows through GroupMembership so it cannot drift from what a member is to a group.
 */
class GroupTopicAccess
{
    /** Everyone admits any signed-in member, not the public (OpenPNE 3 public_flag). */
    public static function canViewBoard(Group $group, Member $member): bool
    {
        if ($group->topic_read_access === TopicReadAccess::MembersOnly) {
            return GroupMembership::isMember($group, $member);
        }

        return true;
    }

    public static function canViewTopic(GroupTopic $topic, Member $member): bool
    {
        return self::canViewBoard($topic->group, $member);
    }

    /** Gates posting topics only — commenting is open to any member (OpenPNE 3 topic_authority). */
    public static function canPostTopic(Group $group, Member $member): bool
    {
        if ($group->topic_post_authority === TopicPostAuthority::AdminsOnly) {
            return GroupMembership::isAdmin($group, $member);
        }

        return GroupMembership::isMember($group, $member);
    }

    /** The author may, but only while still a member (OpenPNE 3 isEditable checks membership first). */
    public static function canEditTopic(GroupTopic $topic, Member $member): bool
    {
        $group = $topic->group;

        if (! GroupMembership::isMember($group, $member)) {
            return false;
        }

        return $member->getKey() === $topic->member_id
            || GroupMembership::isAdmin($group, $member);
    }

    /**
     * OpenPNE 3 let only the admin, not a sub-admin, delete another member's topic
     * (docs/internals/group-boards.md, "Roles").
     */
    public static function canDeleteTopic(GroupTopic $topic, Member $member): bool
    {
        // The owner of an AI account is not asked to be in the group themselves, where they have only the account take part.
        return self::canDeleteAsWriterOrManager($topic, $member)
            || ($member->isOwnerOf($topic->member) && self::canViewTopic($topic, $member));
    }

    private static function canDeleteAsWriterOrManager(GroupTopic $topic, Member $member): bool
    {
        $group = $topic->group;

        if (! GroupMembership::isMember($group, $member)) {
            return false;
        }

        return $member->getKey() === $topic->member_id
            || GroupMembership::canManage($group, $member);
    }

    public static function canComment(GroupTopic $topic, Member $member): bool
    {
        return GroupMembership::isMember($topic->group, $member);
    }

    /** Its author may unless withdrawn, or whoever wrote or manages the topic (OpenPNE 3 isDeletable). The owner of an AI account takes back the account's words alone. */
    public static function canDeleteComment(GroupTopicComment $comment, Member $member): bool
    {
        if ($comment->member_id !== null && $member->getKey() === $comment->member_id) {
            return true;
        }
        if ($member->isOwnerOf($comment->member) && self::canViewTopic($comment->topic, $member)) {
            return true;
        }

        return self::canDeleteAsWriterOrManager($comment->topic, $member);
    }
}
