<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\Actions\SetNonMember;
use App\Features\GroupEvent\EventNonMembers;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupEvent\GroupEventAccess;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Models\GroupEvent;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('set-event-non-member')]
#[Title('Sign up someone without an account')]
#[Description('For an event you may edit: sign up somebody who has no account here, by name, or take them off. They count as taking part and take a place of the capacity; a full event or slot refuses them, and they cannot wait. Only those who may edit the event see the name, and it goes with the event, so write no more than tells them apart: no address or telephone number. A member joins by themselves and is not added here. read-event lists who is there in nonMembers. Naming another slot for one who is there moves them. Asking for what already stands changes nothing.')]
#[IsIdempotent]
#[IsDestructive(false)]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class SetEventNonMemberTool extends GroupEventTool
{
    public function handle(Request $request, SetNonMember $set): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $validated = Validator::make([...$request->all(), 'name' => self::text($request, 'name')], [
            'event_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:'.EventNonMembers::NAME_MAX],
            'participating' => ['required', 'boolean'],
            'slot_id' => ['sometimes', 'nullable', 'integer'],
        ])->validate();
        $event = GroupEvent::find((int) $validated['event_id']);

        if ($event?->group === null || ! GroupEventAccess::canViewEvent($event, $member)) {
            return $this->refused();
        }
        // The caller reads the event, so this tells nothing of what exists.
        if (! GroupEventAccess::canEditEvent($event, $member)) {
            return Response::error('Only who announced this event and the administrators of its group add people to it.');
        }

        try {
            $changed = $validated['participating']
                ? $set->add($member, $event, $validated['name'], isset($validated['slot_id']) ? (int) $validated['slot_id'] : null) !== 'unchanged'
                : $set->remove($member, $event, $validated['name']);
        } catch (GroupEventActionException $e) {
            $why = $e->reason->rosterMessage();

            return $why === null ? $this->refused() : Response::error($why.($e->reason === GroupEventActionFailure::NoSuchSlot ? ' read-event lists them in slots; name one with slot_id.' : ''));
        } catch (ModelNotFoundException) {
            return $this->refused();
        }

        return Response::structured([
            'eventId' => (int) $event->getKey(),
            'name' => $validated['name'],
            'participating' => (bool) $validated['participating'],
            'changed' => $changed,
            'participantCount' => $event->participantCount(),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()->description('The event, as list-events reports it in eventId.'),
            'name' => $schema->string()->max(EventNonMembers::NAME_MAX)->required()->description('What the organizer calls them. To take somebody off, the name as read-event gives it.'),
            'participating' => $schema->boolean()->required()->description('true to sign them up, false to take them off.'),
            'slot_id' => $schema->integer()->description('The slot they take part in, as read-event reports it in slots; only for an event that has them.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'eventId' => $schema->integer()->required(),
            'name' => $schema->string()->required(),
            'participating' => $schema->boolean()->required(),
            'changed' => $schema->boolean()->required()->description('false where the name was there already, or was not there to take off.'),
            'participantCount' => $schema->integer()->required()->description('Everybody who takes part now.'),
        ];
    }
}
