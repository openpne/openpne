<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\Events\EventParticipationChanged;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\Notifications\EventParticipationRow;
use App\Models\GroupEvent;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

class SetParticipation
{
    public function __construct(private readonly EventParticipationRow $row) {}

    /**
     * A full event blocks joining only. Lock the event row so the capacity check and the insert
     * cannot race two joins past the cap.
     */
    public function __invoke(Member $member, GroupEvent $event, bool $joining): void
    {
        if (! GroupEventAccess::canParticipate($event, $member)) {
            throw new GroupEventActionException(GroupEventActionFailure::NotMember);
        }

        $change = DB::transaction(function () use ($member, $event, $joining): ?EventParticipationChanged {
            $locked = GroupEvent::whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            return $this->apply($member, $locked, $joining)
                ? new EventParticipationChanged($locked, $member, $joining, $this->row->tell($locked, $member, $joining))
                : null;
        });

        // Last: on the sync queue a mail server that is down throws from here, with the change already saved.
        if ($change !== null) {
            event($change);
        }
    }

    /**
     * The caller must already be inside a transaction holding $event's row lock; the capacity and
     * membership predicates query under it, so they cannot race a concurrent join. Asking for the
     * state the member is already in succeeds whatever the roster allows, so a repeated press is
     * never answered with an error. A change is the caller's to pass on to EventParticipationRow.
     *
     * @return bool whether anything changed
     */
    public function apply(Member $member, GroupEvent $event, bool $joining): bool
    {
        if ($event->isParticipant($member) === $joining) {
            return false;
        }

        // OpenPNE 3 checks closed/expired before the join-or-leave branch, so both block either
        // direction.
        if ($event->isClosed()) {
            throw new GroupEventActionException(GroupEventActionFailure::EventClosed);
        }
        if ($event->isExpired()) {
            throw new GroupEventActionException(GroupEventActionFailure::EventExpired);
        }

        if (! $joining) {
            $event->participants()->detach($member);

            return true;
        }

        if ($event->isFull()) {
            throw new GroupEventActionException(GroupEventActionFailure::EventAtCapacity);
        }

        $event->participants()->attach($member);

        return true;
    }
}
