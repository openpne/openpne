<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Features\GroupEvent\Data\SlotData;
use App\Models\GroupEvent;
use App\Models\GroupEventSlot;
use App\Models\GroupEventWait;
use App\Models\Member;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** The jobs or times an event is split into (docs/internals/group-boards.md, "Slots of an event"). */
final class EventSlots
{
    public const MAX = 50;

    public const NAME_MAX = 100;

    /** @return array<string, mixed> for a field `slots`; null or an empty list is an event without any */
    public static function rules(): array
    {
        return [
            'slots' => ['sometimes', 'nullable', 'array', 'list', 'max:'.self::MAX],
            'slots.*' => ['array:id,name,capacity'],
            'slots.*.id' => ['nullable', 'integer', 'distinct'],
            'slots.*.name' => ['required', 'string', 'max:'.self::NAME_MAX, 'distinct:strict'],
            'slots.*.capacity' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
        ];
    }

    /** @return array<string, string> */
    public static function attributes(): array
    {
        return ['slots' => __('Slots'), 'slots.*.name' => __('Slot name'), 'slots.*.capacity' => __('Capacity')];
    }

    /**
     * Makes the event's slots those of $slots, in that order. The caller holds the event's row lock, or has just
     * made the event.
     *
     * @param  list<SlotData>  $slots
     *
     * @throws ValidationException when somebody takes part in a slot that is to go
     */
    public static function save(GroupEvent $event, array $slots): void
    {
        $before = $event->slots()->get()->keyBy('id');
        $gone = $before->except(array_filter(array_column($slots, 'id')));
        foreach ($gone as $slot) {
            if ($slot->participantCount() > 0) {
                throw ValidationException::withMessages(['slots' => __('Somebody takes part in “:slot”, so it cannot be removed.', ['slot' => $slot->name])]);
            }
        }
        GroupEventSlot::query()->whereKey($gone->modelKeys())->delete();
        foreach ($slots as $position => $slot) {
            $row = ($slot->id === null ? null : $before->get($slot->id)) ?? $event->slots()->make();
            $row->fill(['name' => $slot->name, 'capacity' => $slot->capacity, 'position' => $position])->save();
        }
        if ($slots !== [] && $before->isEmpty()) {
            // They waited for a place in the whole event, which there is none of now.
            GroupEventWait::query()->where('group_event_id', $event->getKey())->whereNull('group_event_slot_id')->delete();
        }
        $event->unsetRelation('slots');
    }

    /**
     * What a page or a tool shows of each.
     *
     * @return list<array{id: int, name: string, capacity: int|null, participantCount: int, waitingCount: int}>
     */
    public static function overview(GroupEvent $event): array
    {
        $counts = static fn (HasMany $people): Collection => $people->toBase()->whereNotNull('group_event_slot_id')->groupBy('group_event_slot_id')->selectRaw('group_event_slot_id, count(*) as n')->pluck('n', 'group_event_slot_id');
        [$members, $nonMembers] = $event->slots->isEmpty() ? [[], []] : [$counts($event->eventMembers()), $counts($event->nonMembers())];
        $waiting = EventWaitingList::countsBySlot($event);

        return $event->slots->map(static fn (GroupEventSlot $slot): array => [
            'id' => (int) $slot->getKey(),
            'name' => $slot->name,
            'capacity' => $slot->capacity,
            'participantCount' => (int) ($members[$slot->getKey()] ?? 0) + (int) ($nonMembers[$slot->getKey()] ?? 0),
            'waitingCount' => $slot->capacity === null ? 0 : $waiting[$slot->getKey()] ?? 0,
        ])->values()->all();
    }

    /** The slot $member takes part in; null also for one who joined before the event had slots. */
    public static function of(GroupEvent $event, Member $member): ?GroupEventSlot
    {
        $id = $event->eventMembers()->where('member_id', $member->getKey())->value('group_event_slot_id');

        return $id === null ? null : $event->slots->find($id);
    }

    /**
     * @param  array<int>  $eventIds
     * @return array<int, string> event => the slot $member takes part in there
     */
    public static function namesOf(Member $member, array $eventIds): array
    {
        return GroupEventSlot::query()
            ->join('group_event_members', 'group_event_members.group_event_slot_id', '=', 'group_event_slots.id')
            ->where('group_event_members.member_id', $member->getKey())
            ->whereIntegerInRaw('group_event_slots.group_event_id', $eventIds)
            ->pluck('group_event_slots.name', 'group_event_slots.group_event_id')
            ->all();
    }

    /** The event's name, with the slot where the member is in one. */
    public static function nameFor(GroupEvent $event, Member $member): string
    {
        $slot = self::of($event, $member);

        return $slot === null ? $event->name : __(':event (:slot)', ['event' => $event->name, 'slot' => $slot->name]);
    }
}
