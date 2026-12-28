<?php

namespace App\Features\Group\Actions;

use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupRole;
use App\Features\Group\SeatRemoval;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/** See docs/internals/group-boards.md, "The group row is the lock". */
class QuitGroup
{
    public function __invoke(Member $member, Group $group): void
    {
        DB::transaction(function () use ($member, $group): void {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            $membership = GroupMember::query()
                ->where('group_id', $locked->getKey())
                ->where('member_id', $member->getKey())
                ->first();

            if ($membership === null) {
                throw new GroupActionException(GroupActionFailure::NotMember);
            }

            // One admin per group, so the admin must hand off before leaving —
            // OpenPNE 3's "the admin cannot quit".
            if ($membership->role === GroupRole::Admin) {
                throw new GroupActionException(GroupActionFailure::AdminCannotQuit);
            }

            SeatRemoval::of($locked, $member);
        }, attempts: 3);
    }
}
