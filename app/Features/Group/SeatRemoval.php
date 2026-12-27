<?php

declare(strict_types=1);

namespace App\Features\Group;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Collection;

/** Ends a membership together with what stands on it (docs/internals/group-boards.md, "AI accounts leave with their owner"). */
final class SeatRemoval
{
    /** The caller holds the group row's lock and has decided that $member goes. */
    public static function of(Group $locked, Member $member): void
    {
        $leaving = [(int) $member->getKey(), ...self::aiAccountsLeavingWith($locked, [(int) $member->getKey()])->modelKeys()];

        GroupMember::query()
            ->where('group_id', $locked->getKey())
            ->whereIntegerInRaw('member_id', $leaving)
            ->delete();

        if (in_array((int) $locked->pending_admin_member_id, $leaving, true)) {
            $locked->pending_admin_member_id = null;
            $locked->pending_admin_note = null;
            $locked->save();
        }

        ViewerRelations::flush();
    }

    /**
     * An AI account that is the group's admin stays, as an admin leaves no group before handing it over.
     *
     * @param  list<int>  $ownerIds
     * @return Collection<int, Member>
     */
    public static function aiAccountsLeavingWith(Group $group, array $ownerIds): Collection
    {
        if ($group->topic_read_access !== TopicReadAccess::MembersOnly) {
            return new Collection;
        }

        return Member::query()
            ->whereIntegerInRaw('owner_member_id', $ownerIds)
            ->whereIn('id', GroupMember::query()
                ->where('group_id', $group->getKey())
                ->where('role', '!=', GroupRole::Admin->value)
                ->select('member_id'))
            ->orderBy('id')
            ->get(['id', 'name', 'owner_member_id']);
    }
}
