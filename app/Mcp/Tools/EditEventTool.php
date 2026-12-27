<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\Data\SlotData;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\Serializers\McpGroupEventSerializer;
use App\Files\ImageEdit;
use App\Http\Requests\GroupEvent\UpdateEventRequest;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Tools\Concerns\TakesArrangements;
use App\Models\GroupEvent;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('edit-event')]
#[Title('Change when or where your event is')]
#[Description('Change the date, the time, the place, the deadline, the capacity or the slots of an event you announced. Send only what changes; the rest stays. Those taking part are told of a new date, time or place; places a higher capacity adds go to the waiting list first. The title and the text are changed with edit-post.')]
#[IsIdempotent]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class EditEventTool extends GroupEventTool
{
    use TakesArrangements;

    public function handle(Request $request, UpdateEvent $update): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $id = (int) $request->validate(['event_id' => ['required', 'integer', 'min:1']])['event_id'];
        $event = GroupEvent::find($id);

        // The caller's own only: a group's administrator changes another's on the screen, where a person decides it.
        if ($event?->group === null || (int) $event->member_id !== (int) $member->getKey() || ! GroupEventAccess::canEditEvent($event, $member)) {
            return $this->refused();
        }

        $form = self::arrangements($request, new UpdateEventRequest, [], ['name', 'body', 'open_date', 'area', 'open_date_comment']);
        if ($form === []) {
            return Response::error('Nothing to change was sent.');
        }

        // From the event under the lock: another change may have moved the day the deadline is measured against.
        $whole = function (GroupEvent $event) use ($form): GroupEventFormData {
            $now = GroupEventFormData::of($event);
            $data = new GroupEventFormData(
                name: $now->name,
                body: $now->body,
                open_date: $form['open_date'] ?? $now->open_date,
                open_date_comment: $form['open_date_comment'] ?? $now->open_date_comment,
                area: $form['area'] ?? $now->area,
                application_deadline: array_key_exists('application_deadline', $form) ? $form['application_deadline'] : $now->application_deadline,
                capacity: array_key_exists('capacity', $form) ? ($form['capacity'] === null ? null : (int) $form['capacity']) : $now->capacity,
                // '' takes the time away, where null would leave it.
                open_time: (string) (array_key_exists('open_time', $form) ? $form['open_time'] : $event->open_time),
                slots: array_key_exists('slots', $form) ? SlotData::listOf($form['slots'] ?? []) : null,
                accepts_waiting: isset($form['accepts_waiting']) ? (bool) $form['accepts_waiting'] : null,
            );
            if (($form['capacity'] ?? null) !== null && ($data->slots ?? $event->slots->all()) !== []) {
                throw ValidationException::withMessages(['capacity' => [__('This event has slots, each with a capacity of its own.')]]);
            }
            self::refuseLateDeadline($data->open_date, $data->application_deadline);

            return $data;
        };

        try {
            $update($member, $event, $whole, ImageEdit::none());
        } catch (GroupEventActionException|ModelNotFoundException) {
            return $this->refused();
        }

        return Response::structured(['event' => McpGroupEventSerializer::arranged($event)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()->description('The event, as list-events reports it in eventId.'),
            ...self::arrangementArguments($schema, creating: false),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['event' => McpGroupEventSerializer::arrangedSchema($schema)->required()];
    }
}
