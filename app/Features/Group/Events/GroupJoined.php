<?php

namespace App\Features\Group\Events;

use App\Models\Group;
use App\Models\Member;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class GroupJoined implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly Group $group,
        public readonly Member $member,
        /** The administrator who approved the request; null when the member joined without one. */
        public readonly ?Member $approver = null,
    ) {}
}
