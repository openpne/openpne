<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Features\GroupEvent\Events\EventParticipationChanged;
use App\Features\GroupEvent\Notifications\EventParticipationRow;
use App\Models\GroupEvent;
use App\Models\GroupEventSlot;
use App\Models\GroupEventWait;
use App\Models\Member;
use App\Support\Feature;
use App\Support\ReadOnlySite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Who waits for a place in a full event, and who gets one that comes free (docs/internals/group-boards.md,
 * "The waiting list of a full event").
 */
final class EventWaitingList
{
    /** How many names a page lists; the count is exact. */
    public const NAMES = 100;

    public function __construct(private readonly EventParticipationRow $row) {}

    /**
     * Those a free place can go to, in turn. Who has left the group or is locked out keeps the row and is passed
     * over, and is back in the old turn on returning. An event with slots has a list for each.
     *
     * @return Builder<GroupEventWait>
     */
    public static function of(GroupEvent $event, ?GroupEventSlot $slot = null): Builder
    {
        return self::everyoneOf($event)->where('group_event_slot_id', $slot?->getKey());
    }

    /** @return Builder<GroupEventWait> whichever slot they wait for */
    public static function everyoneOf(GroupEvent $event): Builder
    {
        return GroupEventWait::query()
            ->where('group_event_id', $event->getKey())
            // Only a release without the list lets a member join and stay on it.
            ->whereNotIn('member_id', DB::table('group_event_members')->where('group_event_id', $event->getKey())->select('member_id'))
            ->whereIn('member_id', DB::table('group_members')->where('group_id', $event->group_id)->select('member_id'))
            ->whereIn('member_id', Member::query()->where('is_login_rejected', false)->whereNull('withdrawal_started_at')->select('id'))
            ->orderBy('id');
    }

    /** From 1; null for a member who does not wait. */
    public static function positionOf(GroupEvent $event, Member $member): ?int
    {
        $wait = self::everyoneOf($event)->where('member_id', $member->getKey())->first();
        $slot = $wait?->group_event_slot_id === null ? null : $event->slots->find($wait->group_event_slot_id);

        return $wait === null || ($slot ?? $event)->capacity === null ? null : self::of($event, $slot)->where('id', '<=', $wait->getKey())->count();
    }

    public static function countOf(GroupEvent $event, ?GroupEventSlot $slot = null): int
    {
        return ($slot ?? $event)->capacity === null ? 0 : self::of($event, $slot)->count();
    }

    /** @return array<int, int> slot => how many wait for it, in one query */
    public static function countsBySlot(GroupEvent $event): array
    {
        return self::everyoneOf($event)->toBase()->reorder()->whereNotNull('group_event_slot_id')->groupBy('group_event_slot_id')->selectRaw('group_event_slot_id, count(*) as n')->pluck('n', 'group_event_slot_id')->map(intval(...))->all();
    }

    /**
     * Whether nobody new gets in: a free place is spoken for while others wait their turn.
     */
    public static function isFullFor(GroupEvent $event, Member $member, ?GroupEventSlot $slot = null): bool
    {
        $capacity = ($slot ?? $event)->capacity;

        return $capacity !== null
            && self::taken($event, $slot) + self::of($event, $slot)->where('member_id', '!=', $member->getKey())->count() >= $capacity;
    }

    /** The same for somebody without an account. Once no place is given any more, who still waits holds none back. */
    public static function isFullForNonMember(GroupEvent $event, ?GroupEventSlot $slot): bool
    {
        $capacity = ($slot ?? $event)->capacity;
        $inTurn = $event->isClosed() || $event->isExpired() ? 0 : self::of($event, $slot)->count();

        return $capacity !== null && self::taken($event, $slot) + $inTurn >= $capacity;
    }

    private static function taken(GroupEvent $event, ?GroupEventSlot $slot): int
    {
        return ($slot ?? $event)->participantCount();
    }

    /**
     * By the rules of positionOf(), for a whole list in one query.
     *
     * @param  Collection<int, GroupEvent>  $events
     * @return list<int> the events of these that $member waits for; none that is over, as no place opens there any more
     */
    public static function waitedForBy(Member $member, Collection $events): array
    {
        $ids = $events->reject(static fn (GroupEvent $event): bool => $event->isClosed())->modelKeys();
        if ($ids === [] || $member->is_login_rejected || $member->withdrawal_started_at !== null) {
            return [];
        }

        return DB::table('group_event_waits as waits')
            ->join('group_events as events', 'events.id', '=', 'waits.group_event_id')
            ->join('group_members as members', static fn (JoinClause $join) => $join->on('members.group_id', '=', 'events.group_id')->on('members.member_id', '=', 'waits.member_id'))
            ->leftJoin('group_event_members as taken', static fn (JoinClause $join) => $join->on('taken.group_event_id', '=', 'waits.group_event_id')->on('taken.member_id', '=', 'waits.member_id'))
            ->leftJoin('group_event_slots as slots', 'slots.id', '=', 'waits.group_event_slot_id')
            ->where('waits.member_id', $member->getKey())
            ->whereIntegerInRaw('waits.group_event_id', $ids)
            ->whereNull('taken.member_id')
            ->where(static fn (QueryBuilder $capacity) => $capacity->whereNotNull('slots.capacity')
                ->orWhere(static fn (QueryBuilder $whole) => $whole->whereNull('slots.id')->whereNotNull('events.capacity')))
            ->pluck('waits.group_event_id')->map(intval(...))->all();
    }

    /**
     * Gives the free places away, first come first served, and tells who got one. Call it after the change that may
     * have made a place free is committed, and before a member joins: in a transaction of its own, as the gaps a
     * cancellation locks in the roster's index would deadlock with the same on the next event. It does not throw,
     * for that change stands.
     *
     * @return list<int> the members who got a place
     */
    public function fill(int $eventId): array
    {
        if (! Feature::GroupEvent->enabled() || GroupEventWait::query()->where('group_event_id', $eventId)->doesntExist()) {
            return [];
        }

        // Again after a member withdrew under it: their row is off the list then.
        $given = rescue(fn (): array => ReadOnlySite::skip(fn (): array => retry(3, fn (): array => DB::transaction(fn (): array => $this->give($eventId), attempts: 3)), []), []);
        foreach ($given as $change) {
            // On the sync queue a mail server that is down throws from here: the others are told all the same.
            rescue(fn () => event($change));
        }

        return array_map(static fn (EventParticipationChanged $change): int => (int) $change->member->getKey(), $given);
    }

    /**
     * fill() where a place is free and somebody waits, for the page that would show both. A process that ended between a
     * change and its fill() leaves that, and so does somebody in turn who left the group and is back.
     */
    public function fillLeftFree(GroupEvent $event): bool
    {
        if ($event->isClosed() || $event->isExpired()
            // An edit under way gives the places itself, and leaves out those who got one when it tells what it changed.
            || $event->updated_at?->gt(now()->subMinute())
            || GroupEventWait::query()->where('group_event_id', $event->getKey())->doesntExist()) {
            return false;
        }

        $leftFree = $event->slots->isEmpty()
            ? ($event->capacity === null || $event->participantCount() < $event->capacity) && self::of($event)->exists()
            : self::freeSlotWaitedFor($event);

        return $leftFree && $this->fill((int) $event->getKey()) !== [];
    }

    private static function freeSlotWaitedFor(GroupEvent $event): bool
    {
        $waiting = self::countsBySlot($event);

        return $waiting !== [] && array_any(EventSlots::overview($event), static fn (array $slot): bool => isset($waiting[$slot['id']])
            && ($slot['capacity'] === null || $slot['participantCount'] < $slot['capacity']));
    }

    /** @return list<EventParticipationChanged> */
    private function give(int $eventId): array
    {
        $event = GroupEvent::query()->lockForUpdate()->find($eventId);
        if ($event === null || $event->isClosed() || $event->isExpired()) {
            return [];
        }

        // One without a slot waits in an event with slots only where a release without them put the row there.
        return $event->slots->isEmpty() ? $this->giveIn($event, null) : $event->slots->flatMap(fn (GroupEventSlot $slot): array => $this->giveIn($event, $slot))->values()->all();
    }

    /** @return list<EventParticipationChanged> */
    private function giveIn(GroupEvent $event, ?GroupEventSlot $slot): array
    {
        $capacity = ($slot ?? $event)->capacity;
        $free = $capacity === null ? null : $capacity - self::taken($event, $slot);
        if ($free !== null && $free <= 0) {
            return [];
        }

        $waits = self::of($event, $slot)->with('member')->when($free !== null, fn (Builder $query) => $query->limit($free))->get();
        $given = [];
        foreach ($waits as $wait) {
            $event->participants()->attach($wait->member, ['group_event_slot_id' => $slot?->getKey()]);
            $given[] = new EventParticipationChanged($event, $wait->member, true, $this->row->tell($event, $wait->member, true), fromWaitingList: true);
        }
        GroupEventWait::query()->whereKey($waits->modelKeys())->delete();

        return $given;
    }

    /**
     * Read under the lock of the member's row, which holds off a place given to them.
     *
     * @return list<int> the events a member who is about to go leaves a place in
     */
    public static function leftBy(int $memberId): array
    {
        return GroupEvent::query()
            ->where(static fn (Builder $query) => $query->whereNotNull('capacity')->orWhereHas('slots', static fn (Builder $slots) => $slots->whereNotNull('capacity')))
            ->where('open_date', '>=', today()->subDay())
            ->whereIn('id', DB::table('group_event_members')->where('member_id', $memberId)->select('group_event_id'))
            ->pluck('id')
            ->all();
    }
}
