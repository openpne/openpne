<?php

declare(strict_types=1);

namespace App\Features\Post;

use App\Features\Block\BlockLookup;
use App\Features\Diary\DiaryVisibility;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Post;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * {@see PostAccess::canView()} in SQL, for a list of posts of one kind; the two have to answer the same. The query is of the
 * posts that carry an audience: of a comment's or a reply's root, not of the comment.
 */
final class PostScope
{
    /**
     * Every post the viewer may open.
     *
     * @param  Builder<covariant Post>  $query
     * @param  bool  $friends  false leaves out what the author shows to friends, for a list that goes with the friend unit
     */
    public static function readable(Builder $query, Member $viewer, bool $friends = true): void
    {
        if ($query->getModel()::KIND->audience() === Audience::Group) {
            // Not by boards(), which would ask it of every row's group.
            $query->where(fn ($q) => $q
                ->whereIn('group_id', Group::query()->where('topic_read_access', TopicReadAccess::Everyone)->select('id'))
                ->orWhereIn('group_id', GroupMember::query()->where('member_id', $viewer->getKey())->select('group_id')));

            return;
        }

        $visibility = $query->qualifyColumn('visibility');
        $query->where(fn (Builder $audience) => $audience
            ->where($query->qualifyColumn('member_id'), $viewer->getKey())
            ->orWhere($visibility, '<=', Visibility::Members->value)
            ->when($friends, fn (Builder $audience) => $audience->orWhere(fn (Builder $friend) => self::byFriends($friend->where($visibility, Visibility::Friends->value), $viewer))));

        self::withoutBlocks($query, $viewer);
    }

    /**
     * The groups {@see PostAccess::canViewBoard()} lets the viewer read.
     *
     * @param  Builder<Group>  $groups
     */
    public static function boards(Builder $groups, Member $viewer): void
    {
        $groups->where(fn (Builder $either) => $either
            ->where('topic_read_access', '!=', TopicReadAccess::MembersOnly)
            ->orWhereIn('groups.id', GroupMember::query()->where('member_id', $viewer->getKey())->select('group_id')));
    }

    /**
     * What every author opens to the membership at large, neither the viewer's own closed posts nor a friend's. A guest gets the
     * web-public ones only, and is nobody to block.
     *
     * @param  Builder<covariant Post>  $query
     */
    public static function open(Builder $query, ?Member $viewer): void
    {
        if ($viewer === null) {
            self::webPublic($query);

            return;
        }

        $query->where($query->qualifyColumn('visibility'), '<=', Visibility::Members->value);
        self::withoutBlocks($query, $viewer);
    }

    /**
     * The viewer's own posts whatever their audience and a friend's up to friends-only.
     *
     * @param  Builder<covariant Post>  $query
     */
    public static function friends(Builder $query, Member $viewer): void
    {
        $member = $query->qualifyColumn('member_id');

        // With no friends the planner would walk the whole site to find none, so only the viewer's own posts are read.
        if (! DB::table('friendships')->where('member_id', $viewer->getKey())->exists()) {
            $query->where($member, $viewer->getKey());

            return;
        }

        $query->where(fn (Builder $audience) => $audience
            ->where($member, $viewer->getKey())
            ->orWhere(fn (Builder $friend) => self::byFriends($friend->where($query->qualifyColumn('visibility'), '<=', Visibility::Friends->value), $viewer)));

        self::withoutBlocks($query, $viewer);
    }

    /**
     * One author's posts.
     *
     * @param  Builder<covariant Post>  $query
     */
    public static function by(Builder $query, ?Member $viewer, Member $author): void
    {
        if ($viewer === null) {
            self::webPublic($query);
        } elseif (! $viewer->is($author) && BlockLookup::ownerBlocksViewer($author, $viewer)) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('visibility', '<=', Visibility::clearanceFor($viewer, $author)->value);
        }
    }

    /** @param  Builder<covariant Post>  $query */
    private static function byFriends(Builder $query, Member $viewer): void
    {
        $query->whereExists(fn ($sub) => $sub->selectRaw('1')->from('friendships')
            ->where('friendships.member_id', $viewer->getKey())
            ->whereColumn('friendships.friend_id', $query->qualifyColumn('member_id')));
    }

    /** @param  Builder<covariant Post>  $query */
    private static function withoutBlocks(Builder $query, Member $viewer): void
    {
        BlockLookup::excludeOwnersBlockingViewer($query, $viewer, $query->qualifyColumn('member_id'));
    }

    /** @param  Builder<covariant Post>  $query */
    private static function webPublic(Builder $query): void
    {
        // Only a diary has a page for a guest; a timeline post stored as open is one for all members.
        $query->getModel()::KIND === PostKind::Diary && DiaryVisibility::allowsWebPublic()
            ? $query->where('visibility', '<=', Visibility::Open->value)
            : $query->whereRaw('1 = 0');
    }
}
