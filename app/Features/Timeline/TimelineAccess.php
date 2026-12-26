<?php

namespace App\Features\Timeline;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Visibility;

/**
 * The row-level counterpart of {@see TimelineVisibilityScope}, which has to answer the same rule
 * (docs/internals/feature-modules.md, "Authorization and visibility").
 */
final class TimelineAccess
{
    public static function canView(?Member $viewer, TimelinePost $post): bool
    {
        $owner = $post->member;

        if ($viewer === null) {
            // The web-public setting is checked here, not only where a page is routed: a post's
            // images are fetched by URL through FilePolicy, which no timeline page mediates.
            return TimelineVisibility::allowsWebPublic()
                && $post->visibility->value <= Visibility::Open->value;
        }

        if ($viewer->is($owner)) {
            return true;
        }

        if (BlockLookup::ownerBlocksViewer($owner, $viewer)) {
            return false;
        }

        return $post->visibility->opensTo($viewer, $owner);
    }

    /** A thread is one audience, judged at its root: a reply's own author is not consulted. */
    public static function canViewThread(Member $viewer, TimelinePost $post): bool
    {
        $root = $post->in_reply_to_id === null ? $post : $post->parent;

        return $root !== null && self::canView($viewer, $root);
    }

    /** The author's alone, and authoring like a reply: the posting switch and a block that closed the thread to them both stop it. */
    public static function canEdit(Member $viewer, TimelinePost $post): bool
    {
        return self::offersEdit($viewer, $post) && self::canViewThread($viewer, $post);
    }

    /** {@see canEdit()} for a row already drawn to the viewer, without asking its audience again per row. A picture sticker's body is the picture's name, which its sender never wrote. */
    public static function offersEdit(?Member $viewer, TimelinePost $post): bool
    {
        return $viewer !== null && $viewer->is($post->member) && $post->sticker_id === null && TimelinePosting::enabled();
    }

    /** An administrator, or the owner of the AI account that wrote it, deletes only what they can read, so neither opens a post closed to them. */
    public static function canDelete(Member $viewer, TimelinePost $post): bool
    {
        return $viewer->is($post->member)
            || (self::offersDelete($viewer, $post) && self::canViewThread($viewer, $post));
    }

    /** {@see canDelete()} for a row already drawn to the viewer, without asking its audience again per row. */
    public static function offersDelete(?Member $viewer, TimelinePost $post): bool
    {
        return $viewer !== null
            && ($viewer->is($post->member) || $viewer->isOwnerOf($post->member) || $viewer->canAccessAdmin());
    }

    /** Whether it is the role that lets a viewer who may delete the post do so: the question then says it, and the operation is recorded. */
    public static function deletesAsAdministrator(Member $viewer, TimelinePost $post): bool
    {
        return ! $viewer->is($post->member) && ! $viewer->isOwnerOf($post->member);
    }
}
