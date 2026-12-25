<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\OnlyAsThePerson;
use App\Mcp\Attributes\Writes;
use App\Mcp\Tools\Concerns\SpendsMemberBudget;
use App\Models\GroupEvent;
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
#[Description('Say that you take part in an event of a group you belong to, or that you no longer do. It is your own word to the others, so do it only when the member has said so. Asking for what already stands changes nothing.')]
#[IsIdempotent]
#[IsDestructive(false)]
#[Writes]
#[AsMember]
#[OnlyAsThePerson]
class SetEventParticipationTool extends GroupEventTool
{
    use SpendsMemberBudget;

    public function handle(Request $request, SetParticipation $set): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }
        if (($throttled = $this->overBudget($member, 'posting', 'mcp-posting', 'posts and changes')) !== null) {
            return $throttled;
        }

        $validated = $request->validate(['event_id' => ['required', 'integer', 'min:1'], 'participating' => ['required', 'boolean']]);
        $event = GroupEvent::find((int) $validated['event_id']);

        if ($event?->group === null) {
            return $this->refused();
        }

        try {
            $set($member, $event, (bool) $validated['participating']);
        } catch (GroupEventActionException $e) {
            // Over, past its deadline or full: the caller may read the event, whose page says the same.
            $why = $e->reason->rosterMessage();

            return $why === null ? $this->refused() : Response::error($why);
        } catch (ModelNotFoundException) {
            return $this->refused();
        }

        return Response::structured([
            'eventId' => (int) $event->getKey(),
            'participating' => $event->isParticipant($member),
            'participantCount' => $event->participants()->count(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()->description('The event, as list-events reports it in eventId.'),
            'participating' => $schema->boolean()->required()->description('true to take part, false to cancel.'),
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
            'participantCount' => $schema->integer()->required(),
        ];
    }
}
