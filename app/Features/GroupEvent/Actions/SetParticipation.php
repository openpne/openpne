<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\Events\EventParticipationChanged;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\Notifications\EventParticipationRow;
use App\Models\GroupEvent;
use App\Models\GroupEventSlot;
use App\Models\GroupEventWait;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

class SetParticipation
{
    public function __construct(private readonly EventParticipationRow $row, private readonly EventWaitingList $waiting) {}

    /**
     * A full event blocks joining only. Lock the event row so the capacity check and the insert
     * cannot race two joins past the cap.
     */
    public function __invoke(Member $member, GroupEvent $event, bool $joining, ?int $slotId = null): void
    {
        if (! GroupEventAccess::canParticipate($event, $member)) {
            throw new GroupEventActionException(GroupEventActionFailure::NotMember);
        }

        if ($joining) {
            $this->waiting->fill((int) $event->getKey());
        }
        $moved = false;
        $change = DB::transaction(function () use ($member, $event, $joining, $slotId, &$moved): ?EventParticipationChanged {
            $locked = GroupEvent::whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            // Nobody is told of a change of slot: the member takes part as before.
            if ($joining && $slotId !== null && $locked->isParticipant($member)) {
                $moved = $this->move($member, $locked, $slotId);

                return null;
            }

            return $this->apply($member, $locked, $joining, $slotId)
                ? new EventParticipationChanged($locked, $member, $joining, $this->row->tell($locked, $member, $joining))
                : null;
        }, attempts: 3);
        if ($moved || ($change !== null && ! $joining)) {
            $this->waiting->fill((int) $event->getKey());
        }

        // Last: on the sync queue a mail server that is down throws from here, with the change already saved.
        if ($change !== null) {
            event($change);
        }
    }

    /**
     * The caller must already be inside a transaction holding $event's row lock; the capacity and
     * membership predicates query under it, so they cannot race a concurrent join. Asking for the
     * state the member is already in succeeds whatever the roster allows, so a repeated press is
     * never answered with an error. A change is the caller's to pass on to EventParticipationRow, and a
     * cancellation to EventWaitingList::fill() once it is committed; before a joining, fill() goes first.
     *
     * @return bool whether anything changed
     */
    public function apply(Member $member, GroupEvent $event, bool $joining, ?int $slotId = null): bool
    {
        if ($event->isParticipant($member) === $joining) {
            if (! $joining) {
                // Who only waits and says they are not coming must not be given a place later.
                self::takeOffWaitingList($member, $event);
            }

            return false;
        }
        $this->refuseUnlessOpen($event);
        $slot = $joining ? self::slot($event, $slotId) : null;

        if ($joining && EventWaitingList::isFullFor($event, $member, $slot)) {
            throw new GroupEventActionException($slot === null ? GroupEventActionFailure::EventAtCapacity : GroupEventActionFailure::SlotAtCapacity);
        }

        $joining ? $event->participants()->attach($member, ['group_event_slot_id' => $slot?->getKey()]) : $event->participants()->detach($member);
        // Also on a cancellation, as a release without the list lets a member join and stay on it.
        self::takeOffWaitingList($member, $event);

        return true;
    }

    /** By its id: a delete that finds nothing would lock the gap where the next member goes on the list. */
    private static function takeOffWaitingList(Member $member, GroupEvent $event): void
    {
        GroupEventWait::query()->whereKey(GroupEventWait::query()->where('group_event_id', $event->getKey())->where('member_id', $member->getKey())->pluck('id'))->delete();
    }

    /** To another slot of the event, keeping the place in this one where that is full. */
    private function move(Member $member, GroupEvent $event, int $slotId): bool
    {
        if (EventSlots::of($event, $member)?->getKey() === $slotId) {
            return false;
        }
        $this->refuseUnlessOpen($event);
        $slot = self::slot($event, $slotId);
        if (EventWaitingList::isFullFor($event, $member, $slot)) {
            throw new GroupEventActionException(GroupEventActionFailure::SlotAtCapacity);
        }
        $event->participants()->updateExistingPivot($member->getKey(), ['group_event_slot_id' => $slot?->getKey()]);

        return true;
    }

    /**
     * The slot asked for, which an event with slots needs and another has none of. A caller that puts the member on a
     * waiting list asks the same.
     */
    public static function slot(GroupEvent $event, ?int $slotId): ?GroupEventSlot
    {
        if ($event->slots->isEmpty() && $slotId === null) {
            return null;
        }

        return ($slotId === null ? null : $event->slots->find($slotId)) ?? throw new GroupEventActionException(GroupEventActionFailure::NoSuchSlot);
    }

    /** OpenPNE 3 checks both before the join-or-leave branch, so they block either direction. */
    private function refuseUnlessOpen(GroupEvent $event): void
    {
        if ($event->isClosed()) {
            throw new GroupEventActionException(GroupEventActionFailure::EventClosed);
        }
        if ($event->isExpired()) {
            throw new GroupEventActionException(GroupEventActionFailure::EventExpired);
        }
    }
}
