<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Actions\SetWaiting;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\OnlyAsThePerson;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('set-event-participation')]
#[Title('Join an event or cancel')]
#[Description('Say that you take part in an event of a group you belong to, or that you no longer do. It is your own word to the others, so do it only when the member has said so. A full event has a waiting list, unless its organizer does without one (waitingList in read-event): with wait_if_full you go on it, and when a place opens on your turn before the deadline you take part without being asked again, and are notified. Canceling takes you off it too. An event split into slots, such as jobs or times, wants one of them in slot_id; naming another moves you there, or is refused where that one is full, and then you keep the one you have. To wait for a full slot while you are in another, cancel first. Asking for what already stands changes nothing. Whoever made the event sees in their notifications who joins and who cancels.')]
#[IsIdempotent]
#[IsDestructive(false)]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
#[OnlyAsThePerson]
class SetEventParticipationTool extends GroupEventTool
{
    public function handle(Request $request, SetParticipation $set, SetWaiting $setWaiting): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $validated = $request->validate(['event_id' => ['required', 'integer', 'min:1'], 'participating' => ['required', 'boolean'], 'wait_if_full' => ['sometimes', 'nullable', 'boolean'], 'slot_id' => ['sometimes', 'nullable', 'integer']]);
        $participating = (bool) $validated['participating'];
        $slotId = isset($validated['slot_id']) ? (int) $validated['slot_id'] : null;
        $event = GroupEvent::find((int) $validated['event_id']);

        if ($event?->group === null) {
            return $this->refused();
        }

        try {
            if ($participating && ($validated['wait_if_full'] ?? false)) {
                $setWaiting($member, $event, true, $slotId);
            } elseif ($participating) {
                $set($member, $event, true, $slotId);
            } else {
                // Off the list first, or a place that comes free in between is theirs after all.
                $setWaiting($member, $event, false);
                $set($member, $event, false);
            }
        } catch (GroupEventActionException $e) {
            // Over, past its deadline or full: the caller may read the event, whose page says the same.
            $why = $e->reason->rosterMessage();

            return match (true) {
                $why === null => $this->refused(),
                $e->reason === GroupEventActionFailure::EventAtCapacity => Response::error($why.self::waitingHint($event, $member)),
                $e->reason === GroupEventActionFailure::SlotAtCapacity => Response::error($why.($event->isParticipant($member) ? ' You keep the slot you are in.' : self::waitingHint($event, $member))),
                $e->reason === GroupEventActionFailure::NoSuchSlot => Response::error($why.' read-event lists them in slots; name one with slot_id.'),
                default => Response::error($why),
            };
        } catch (ModelNotFoundException) {
            return $this->refused();
        }

        return Response::structured([
            'eventId' => (int) $event->getKey(),
            'participating' => $event->isParticipant($member),
            'slotId' => $event->slots->isEmpty() ? null : EventSlots::of($event, $member)?->getKey(),
            'waitingPosition' => EventWaitingList::positionOf($event, $member),
            'participantCount' => $event->participantCount(),
        ]);
    }

    private static function waitingHint(GroupEvent $event, Member $member): string
    {
        return match (true) {
            EventWaitingList::positionOf($event, $member) !== null => ' You are on its waiting list and keep your turn.',
            $event->accepts_waiting => ' wait_if_full puts you on its waiting list.',
            default => ' It has no waiting list.',
        };
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()->description('The event, as list-events reports it in eventId.'),
            'participating' => $schema->boolean()->required()->description('true to take part, false to cancel.'),
            'wait_if_full' => $schema->boolean()->description('With participating true: go on the waiting list where the event is full. Left out, a full event refuses.'),
            'slot_id' => $schema->integer()->description('The slot to take part in, or to wait for, as read-event reports it in slots; only for an event that has them.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'eventId' => $schema->integer()->required(),
            'participating' => $schema->boolean()->required(),
            'slotId' => $schema->integer()->nullable()->required()->description('The slot you take part in, where the event has them.'),
            'waitingPosition' => $schema->integer()->nullable()->required()->description('Your turn on the waiting list, from 1; null when you do not wait.'),
            'participantCount' => $schema->integer()->required(),
        ];
    }
}
