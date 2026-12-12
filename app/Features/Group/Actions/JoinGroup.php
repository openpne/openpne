<?php

namespace App\Features\Group\Actions;

use App\Features\Group\Events\GroupJoined;
use App\Features\Group\Events\GroupJoinRequested;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTalk\TalkReadCursor;
use App\Models\Group;
use App\Models\Member;
use App\Support\RequestRepeatLimit;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;

/**
 * Membership, the pending request and the join policy are read under the group-row lock, so an
 * approval landing meanwhile is refused rather than counted or re-requested (on MySQL; SQLite takes no row lock).
 */
class JoinGroup
{
    /** True when it opened a request to an approval group, false when the member joined outright. */
    public function __invoke(Member $member, Group $group, ?string $note = null): bool
    {
        $requested = DB::transaction(function () use ($member, $group, $note): bool {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            if (GroupMembership::isMember($locked, $member)) {
                throw new GroupActionException(GroupActionFailure::AlreadyMember);
            }

            // Refused under either policy: one flipped Approval→Open between applying and re-joining
            // must not leave both a membership and a stale request.
            if (GroupMembership::isPending($locked, $member)) {
                throw new GroupActionException(GroupActionFailure::AlreadyRequested);
            }

            if ($locked->register_policy === JoinPolicy::Approval) {
                DB::table('group_join_requests')->insert([
                    'group_id' => $locked->getKey(),
                    'member_id' => $member->getKey(),
                    'note' => $note,
                    'created_at' => now(),
                ]);

                $wait = RequestRepeatLimit::spend('group-join', $member->getKey(), $locked->getKey());
                if ($wait > 0) {
                    throw new GroupActionException(GroupActionFailure::TooManyRequests, $wait);
                }

                GroupJoinRequested::dispatch($locked, $member);

                return true;
            }

            $locked->members()->forceCreate([
                'member_id' => $member->getKey(),
                'role' => GroupRole::Member,
                // Everything said before joining counts as read (TalkReadCursor).
                ...TalkReadCursor::snapshot((int) $locked->getKey()),
            ]);

            GroupJoined::dispatch($locked, $member);

            return false;
        });

        if (! $requested) {
            ViewerRelations::flush();
        }

        return $requested;
    }
}
