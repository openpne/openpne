<?php

namespace App\Features\Group\Actions;

use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

class RemoveGroupCover
{
    public function __invoke(Member $actor, Group $group): void
    {
        $removed = DB::transaction(function () use ($actor, $group) {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            // Re-checked under the lock (docs/internals/group-boards.md, "The group row is the lock").
            if (! GroupMembership::canManage($locked, $actor)) {
                throw new GroupActionException(GroupActionFailure::NotManager);
            }

            $removed = $locked->cover()->with('file')->first();
            $locked->cover()->delete();

            return $removed;
        });

        // Bytes are irreversible on a backend outside the database; purge only now the delete is committed.
        $removed?->file?->delete();
    }
}
