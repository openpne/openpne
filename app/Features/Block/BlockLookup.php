<?php

namespace App\Features\Block;

use App\Models\Member;
use App\Support\Feature;
use App\Support\ViewerRelations;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** See docs/internals/feature-modules.md, "Authorization and visibility". */
class BlockLookup
{
    /**
     * The ids a block on $member may be held under: their own, and their owner's for an AI account.
     * Every read of "does this block reach $member" goes through this or restates it in SQL.
     *
     * @return non-empty-list<int>
     */
    public static function idsBlockedAs(Member $member): array
    {
        $id = (int) $member->getKey();

        // A model read with a narrowed select carries no owner, which must not read as "has none".
        $ownerId = array_key_exists('owner_member_id', $member->getAttributes())
            ? $member->owner_member_id
            : DB::table('members')->where('id', $id)->value('owner_member_id');

        return $ownerId === null ? [$id] : [$id, (int) $ownerId];
    }

    /**
     * Whether $blocker's own block list names $target, for managing that list. Not a visibility
     * rule: a block that reaches an AI account through its owner answers false here.
     */
    public static function blockListNames(Member $blocker, Member $target): bool
    {
        return DB::table('member_blocks')
            ->where('blocker_id', $blocker->getKey())
            ->where('blocked_id', $target->getKey())
            ->exists();
    }

    /** Whether the settings lead to $member's block list: with the unit off, only while there is a block to lift. */
    public static function listOfferedTo(Member $member): bool
    {
        return Feature::Block->enabled()
            || DB::table('member_blocks')->where('blocker_id', $member->getKey())->exists();
    }

    public static function hasAnyBlockBetween(Member $a, Member $b): bool
    {
        return DB::table('member_blocks')
            ->where(function ($q) use ($a, $b) {
                $q->where('blocker_id', $a->getKey())->whereIn('blocked_id', self::idsBlockedAs($b));
            })
            ->orWhere(function ($q) use ($a, $b) {
                $q->where('blocker_id', $b->getKey())->whereIn('blocked_id', self::idsBlockedAs($a));
            })
            ->exists();
    }

    public static function ownerBlocksViewer(Member $owner, Member $viewer): bool
    {
        $known = app(ViewerRelations::class)->ownerBlocksViewer($owner, $viewer);

        if ($known !== null) {
            return $known;
        }

        return DB::table('member_blocks')
            ->where('blocker_id', $owner->getKey())
            ->whereIn('blocked_id', self::idsBlockedAs($viewer))
            ->exists();
    }

    /**
     * Must answer as {@see ownerBlocksViewer()} does, or a feed lists a row whose own page 404s for
     * this viewer.
     *
     * @param  string  $ownerColumn  qualified owner-id column on the query's table (e.g. `diaries.member_id`)
     */
    public static function excludeOwnersBlockingViewer(Builder $query, Member $viewer, string $ownerColumn): void
    {
        $viewerIds = self::idsBlockedAs($viewer);

        $query->whereNotExists(function (Builder $sub) use ($viewerIds, $ownerColumn) {
            $sub->select(DB::raw(1))
                ->from('member_blocks')
                ->whereColumn('member_blocks.blocker_id', $ownerColumn)
                ->whereIn('member_blocks.blocked_id', $viewerIds);
        });
    }

    /**
     * Must answer as {@see hasAnyBlockBetween()} does, or a fan-out reaches a blocked pair.
     *
     * The ids are read first: these queries walk the whole membership, and a condition asked of each
     * member took seconds for someone hundreds of members block (docs/internals/feature-modules.md,
     * "Authorization and visibility"). A block made after this call is not in the query, so a caller
     * that goes on for longer asks again.
     *
     * @param  string  $memberColumn  qualified member-id column on the query's table (e.g. `members.id`), never NULL
     */
    public static function excludeBlockedBetween(Builder $query, Member $other, string $memberColumn): void
    {
        $ids = self::idsBlockedBetween($other);

        if ($ids !== []) {
            $query->whereIntegerNotInRaw($memberColumn, $ids);
        }
    }

    /**
     * Everyone {@see hasAnyBlockBetween()} answers true for with $other.
     *
     * @return list<int>
     */
    public static function idsBlockedBetween(Member $other): array
    {
        $otherId = $other->getKey();

        return DB::table('member_blocks')->whereIn('blocked_id', self::idsBlockedAs($other))->select('blocker_id as id')
            ->union(DB::table('member_blocks')->where('blocker_id', $otherId)->select('blocked_id'))
            // The AI accounts of those $other blocks.
            ->union(DB::table('members')
                ->join('member_blocks', 'member_blocks.blocked_id', '=', 'members.owner_member_id')
                ->where('member_blocks.blocker_id', $otherId)
                ->select('members.id'))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
