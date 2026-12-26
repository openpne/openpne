<?php

declare(strict_types=1);

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\EventNonMembers;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupEvent\GroupEventAccess;
use App\Models\GroupEvent;
use App\Models\GroupEventNonMember;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * The organizer signs up somebody without an account, or takes them off. Also after the deadline and the event, when
 * a member can change nothing: a late call by telephone, or who came in the end.
 */
class SetNonMember
{
    public function __construct(private readonly EventWaitingList $waiting) {}

    /**
     * A name that is there is not put there twice, so a press can be repeated; with another slot it moves to that.
     *
     * @return 'added'|'moved'|'unchanged'
     */
    public function add(Member $actor, GroupEvent $event, string $name, ?int $slotId = null): string
    {
        $this->authorize($actor, $event);
        // Who waits goes first, as when a member joins.
        $this->waiting->fill((int) $event->getKey());

        $done = DB::transaction(function () use ($event, $name, $slotId): string {
            $locked = GroupEvent::whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            // Compared here, as the databases differ in which names they take for the same.
            $people = $locked->nonMembers()->get();
            $there = $people->first(static fn (GroupEventNonMember $person): bool => $person->name === $name);
            if ($there !== null && ($slotId === null || $there->group_event_slot_id === $slotId)) {
                return 'unchanged';
            }
            if ($there === null && $people->count() >= EventNonMembers::MAX) {
                throw new GroupEventActionException(GroupEventActionFailure::TooManyNonMembers);
            }
            $slot = SetParticipation::slot($locked, $slotId);
            if (EventWaitingList::isFullForNonMember($locked, $slot)) {
                throw new GroupEventActionException($slot === null ? GroupEventActionFailure::EventAtCapacity : GroupEventActionFailure::SlotAtCapacity);
            }
            $there === null
                ? $locked->nonMembers()->create(['name' => $name, 'group_event_slot_id' => $slot?->getKey()])
                : $there->update(['group_event_slot_id' => $slot?->getKey()]);

            return $there === null ? 'added' : 'moved';
        }, attempts: 3);
        if ($done === 'moved') {
            $this->waiting->fill((int) $event->getKey());
        }

        return $done;
    }

    /** @param  int|string  $who  the row's id or the name */
    public function remove(Member $actor, GroupEvent $event, int|string $who): bool
    {
        $this->authorize($actor, $event);
        $removed = DB::transaction(function () use ($event, $who): bool {
            $locked = GroupEvent::whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            return $locked->nonMembers()->get()->first(static fn (GroupEventNonMember $person): bool => is_int($who) ? $person->getKey() === $who : $person->name === $who)?->delete() ?? false;
        }, attempts: 3);
        if ($removed) {
            $this->waiting->fill((int) $event->getKey());
        }

        return $removed;
    }

    private function authorize(Member $actor, GroupEvent $event): void
    {
        if (! GroupEventAccess::canEditEvent($event, $actor)) {
            throw new GroupEventActionException(GroupEventActionFailure::CannotEdit);
        }
    }
}
