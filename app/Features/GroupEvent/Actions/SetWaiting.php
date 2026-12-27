<?php

declare(strict_types=1);

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\Events\EventParticipationChanged;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\Notifications\EventParticipationRow;
use App\Models\GroupEvent;
use App\Models\GroupEventWait;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/** Puts a member on the waiting list of a full event, or takes them off it. */
class SetWaiting
{
    public function __construct(private readonly SetParticipation $participation, private readonly EventParticipationRow $row, private readonly EventWaitingList $waiting) {}

    /** @return bool whether the member takes part now: a place that came free before the press is theirs at once */
    public function __invoke(Member $member, GroupEvent $event, bool $waiting, ?int $slotId = null): bool
    {
        if (! GroupEventAccess::canParticipate($event, $member)) {
            throw new GroupEventActionException(GroupEventActionFailure::NotMember);
        }

        $id = (int) $event->getKey();
        if (! $waiting) {
            DB::transaction(function () use ($member, $id): void {
                GroupEvent::whereKey($id)->lockForUpdate()->firstOrFail();
                GroupEventWait::query()->whereKey(GroupEventWait::query()->where('group_event_id', $id)->where('member_id', $member->getKey())->pluck('id'))->delete();
            }, attempts: 3);

            return $event->isParticipant($member);
        }

        // Who is in one slot waits for no other: they move there or keep the place they have.
        if ($slotId !== null && $event->isParticipant($member)) {
            ($this->participation)($member, $event, true, $slotId);

            return true;
        }

        $this->waiting->fill($id);
        $change = DB::transaction(function () use ($member, $id, $slotId): ?EventParticipationChanged {
            $locked = GroupEvent::whereKey($id)->lockForUpdate()->firstOrFail();
            if (! $locked->isParticipant($member) && ! $locked->isClosed() && ! $locked->isExpired() && EventWaitingList::isFullFor($locked, $member, $slot = SetParticipation::slot($locked, $slotId))) {
                $wait = GroupEventWait::query()->where('group_event_id', $id)->where('member_id', $member->getKey())->first();
                // One list at a time, and at the end of another slot's.
                if ($wait === null || $wait->group_event_slot_id !== $slot?->getKey()) {
                    if (! $locked->accepts_waiting) {
                        throw new GroupEventActionException($slot === null ? GroupEventActionFailure::EventAtCapacity : GroupEventActionFailure::SlotAtCapacity);
                    }
                    $wait?->delete();
                    GroupEventWait::query()->create(['group_event_id' => $id, 'member_id' => $member->getKey(), 'group_event_slot_id' => $slot?->getKey()]);
                }

                return null;
            }

            return $this->participation->apply($member, $locked, joining: true, slotId: $slotId)
                ? new EventParticipationChanged($locked, $member, true, $this->row->tell($locked, $member, true))
                : null;
        }, attempts: 3);

        if ($change !== null) {
            event($change);
        } else {
            // A withdrawal does not take the event's lock: one that ended meanwhile found nobody on the list.
            $this->waiting->fill($id);
        }

        return $event->isParticipant($member);
    }
}
