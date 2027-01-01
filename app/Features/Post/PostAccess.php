<?php

declare(strict_types=1);

namespace App\Features\Post;

use App\Features\Block\BlockLookup;
use App\Features\Diary\DiaryVisibility;
use App\Features\DirectMessage\DirectMessageAccess;
use App\Features\Group\GroupMembership;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Timeline\TimelinePosting;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Post;
use App\Models\TimelinePost;
use App\Support\Visibility;

/**
 * Who may read, answer, change and delete a post, of every kind. A comment and a reply are read by whoever reads the post they
 * are under: the question is put to its root. {@see PostScope} answers the same in SQL
 * (docs/internals/feature-modules.md, "Authorization and visibility").
 */
final class PostAccess
{
    /** Null is a post gone since it was named. */
    public static function canView(?Member $viewer, ?Post $post): bool
    {
        $root = $post?->root();

        return $root !== null && match ($root::KIND->audience()) {
            Audience::Author => self::authorOpensTo($root, $viewer),
            Audience::Group => $viewer !== null && $root->group !== null && self::canViewBoard($root->group, $viewer),
            Audience::Correspondents => $viewer !== null && DirectMessageAccess::canViewMessage($root, $viewer),
        };
    }

    private static function authorOpensTo(Post $post, ?Member $viewer): bool
    {
        if ($viewer === null) {
            // The web-public switch is checked here, not only where a page is routed: a diary's images are fetched by URL.
            return $post::KIND === PostKind::Diary && DiaryVisibility::allowsWebPublic() && $post->visibility->value <= Visibility::Open->value;
        }

        return $viewer->is($post->member)
            || (! BlockLookup::ownerBlocksViewer($post->member, $viewer) && $post->visibility->opensTo($viewer, $post->member));
    }

    /**
     * Everyone admits any signed-in member, not the public (OpenPNE 3 public_flag). Topics, events and talk share it, and none
     * filters by row: neither whether the author is still in the group nor a block (docs/internals/group-talk.md,
     * "History carries no per-row filter").
     */
    public static function canViewBoard(Group $group, Member $member): bool
    {
        return $group->topic_read_access !== TopicReadAccess::MembersOnly || GroupMembership::isMember($group, $member);
    }

    /** Gates posting topics and events only: commenting and talking are open to any member (OpenPNE 3 topic_authority). */
    public static function canPost(Group $group, Member $member): bool
    {
        return $group->topic_post_authority === TopicPostAuthority::AdminsOnly
            ? GroupMembership::isAdmin($group, $member)
            : GroupMembership::isMember($group, $member);
    }

    /** Commenting, reacting, voting and taking part: in a group for its members, elsewhere for whoever reads the post. */
    public static function canAnswer(?Member $member, ?Post $post): bool
    {
        $root = $post?->root();
        if ($member === null || $root === null) {
            return false;
        }

        return $root::KIND->audience() === Audience::Group
            ? $root->group !== null && GroupMembership::isMember($root->group, $member)
            : self::canView($member, $root);
    }

    public static function canEdit(Member $member, ?Post $post): bool
    {
        return $post !== null && match ($post::KIND) {
            PostKind::Diary => self::wrote($member, $post),
            // The author may, but only while still a member (OpenPNE 3 isEditable checks membership first).
            PostKind::Topic, PostKind::Event => $post->group !== null && GroupMembership::isMember($post->group, $member)
                && (self::wrote($member, $post) || GroupMembership::isAdmin($post->group, $member)),
            PostKind::Timeline => self::offersEdit($member, $post) && self::canAnswer($member, $post),
            PostKind::Talk => $post->group !== null && GroupTalkPermissions::for($post->group, $member)->canEdit($post),
            PostKind::DiaryComment, PostKind::TopicComment, PostKind::EventComment, PostKind::Message => false,
        };
    }

    /** {@see canEdit()} for a timeline row already drawn to the viewer, without asking its audience again per row. A picture sticker's body is the picture's name, which its sender never wrote. */
    public static function offersEdit(?Member $viewer, TimelinePost $post): bool
    {
        return self::wrote($viewer, $post) && $post->sticker_id === null && TimelinePosting::enabled();
    }

    /** The owner of an AI account takes back its words where they can read them, without having to be in the group themselves. */
    public static function canDelete(Member $member, Post $post): bool
    {
        if ($post instanceof GroupMessage) {
            return GroupTalkPermissions::for($post->group, $member)->canDelete($post);
        }

        // The post a comment is under may be deleted while the request runs. A direct message is taken off one side's list, never deleted for both.
        $root = $post->root();
        if ($root === null || $root::KIND === PostKind::Message) {
            return false;
        }

        return ($member->isOwnerOf($post->member) && self::canView($member, $post)) || match ($post::KIND) {
            PostKind::Diary => self::wrote($member, $post),
            PostKind::DiaryComment => self::wrote($member, $post) || self::wrote($member, $root),
            // OpenPNE 3 let only the admin, not a sub-admin, delete another member's topic (docs/internals/group-boards.md, "Roles").
            PostKind::Topic, PostKind::Event => GroupMembership::isMember($post->group, $member)
                && (self::wrote($member, $post) || GroupMembership::canManage($post->group, $member)),
            PostKind::TopicComment, PostKind::EventComment => self::wrote($member, $post)
                || (GroupMembership::isMember($root->group, $member)
                    && (self::wrote($member, $root) || GroupMembership::canManage($root->group, $member))),
            // An administrator deletes only what they can read, so the role opens no post closed to them.
            PostKind::Timeline => self::wrote($member, $post) || ($member->canAccessAdmin() && self::canView($member, $post)),
            PostKind::Talk, PostKind::Message => false,
        };
    }

    /** {@see canDelete()} for a row of a diary or the timeline already drawn to the viewer, without asking its audience again per row. */
    public static function offersDelete(?Member $viewer, Post $post): bool
    {
        return $viewer !== null && (self::wrote($viewer, $post) || $viewer->isOwnerOf($post->member) || match ($post::KIND) {
            PostKind::DiaryComment => self::wrote($viewer, $post->root()),
            PostKind::Timeline => $viewer->canAccessAdmin(),
            default => false,
        });
    }

    /** Whether it is the role that lets a viewer who may delete the post do so: the question then says it, and the operation is recorded. */
    public static function deletesAsAdministrator(Member $viewer, Post $post): bool
    {
        return ! self::wrote($viewer, $post) && ! $viewer->isOwnerOf($post->member);
    }

    /** The event of $group that a new one there may be made from: any that $member may read. $id is as the request sent it. */
    public static function copySource(Group $group, Member $member, mixed $id): ?GroupEvent
    {
        $id = filter_var($id, FILTER_VALIDATE_INT);
        $event = $id === false ? null : $group->events()->find($id)?->setRelation('group', $group);

        return self::canView($member, $event) ? $event : null;
    }

    /** A withdrawn author's post is nobody's. */
    private static function wrote(?Member $member, Post $post): bool
    {
        return $member !== null && $post->member_id !== null && (int) $post->member_id === (int) $member->getKey();
    }
}
