<?php

namespace App\Features\Group\Actions;

use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * Any current admin may withdraw it, not only the one who asked: the nomination is the group's state.
 * Only the nominee the caller names is cleared, so a stale screen cannot withdraw a later nomination
 * of someone else (docs/internals/group-boards.md, "The group row is the lock").
 */
class CancelAdminTransfer
{
    public function __invoke(Member $actor, Group $group, Member $nominee): void
    {
        DB::transaction(function () use ($actor, $group, $nominee): void {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            if (! GroupMembership::isAdmin($locked, $actor)) {
                throw new GroupActionException(GroupActionFailure::NotAdmin);
            }

            if ((int) $locked->pending_admin_member_id !== (int) $nominee->getKey()) {
                throw new GroupActionException(GroupActionFailure::NotPending);
            }

            $locked->pending_admin_member_id = null;
            $locked->save();
        });
    }
}
