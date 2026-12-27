<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Actions;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Whether all its owner writes in one group calls the account, without its being named (docs/internals/ai-calls.md). */
class SetHearsOwner
{
    /** @throws ModelNotFoundException where the account is not in the group */
    public function __invoke(Member $aiAccount, Group $group, bool $on): void
    {
        $seat = GroupMember::where('group_id', $group->getKey())->where('member_id', $aiAccount->getKey())->firstOrFail();
        $seat->forceFill(['hears_owner' => $on])->save();
    }
}
