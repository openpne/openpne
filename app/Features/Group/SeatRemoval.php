<?php

declare(strict_types=1);

namespace App\Features\Group;

use App\Features\GroupTodo\Actions\ReleaseTodos;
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
        app(ReleaseTodos::class)($locked, $leaving);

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

    /**
     * What to tell whoever has just closed the group to all but its members: an AI account may be in it whose owner
     * is not. It stays, as it may have been let in as itself, but whoever closed the group has to know.
     *
     * @param  TopicReadAccess  $before  who could read it until then
     */
    public static function noteOnClosing(Group $group, TopicReadAccess $before): ?string
    {
        if ($before === TopicReadAccess::MembersOnly || $group->topic_read_access !== TopicReadAccess::MembersOnly) {
            return null;
        }

        $seated = GroupMember::query()->where('group_id', $group->getKey())->select('member_id');
        $names = Member::query()
            ->whereNotNull('owner_member_id')
            ->whereIn('id', $seated)
            ->whereNotIn('owner_member_id', $seated)
            ->orderBy('id')
            ->pluck('name');

        return $names->isEmpty() ? null : __('These AI accounts are members of this %community%, though the members they belong to are not, and go on reading it: :names. If they should not, whoever manages the %community% can drop them from it.', ['names' => $names->implode(__(', '))]);
    }
}
