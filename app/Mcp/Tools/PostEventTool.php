<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\Data\SlotData;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Serializers\McpGroupEventSerializer;
use App\Http\Requests\GroupEvent\StoreEventRequest;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
use App\Mcp\Tools\Concerns\TakesArrangements;
use App\Models\Group;
use App\Support\BodyFormat;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('post-event')]
#[Title('Announce an event')]
#[Description('Announce an event in a group you belong to, as you. The group\'s members are notified. Some groups let only their administrator announce one. Announcing it does not make you a participant.')]
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class PostEventTool extends GroupEventTool
{
    use TakesArrangements;

    public function handle(Request $request, CreateEvent $create): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        self::refuseImages($request);

        $groupId = (int) $request->validate(['group_id' => ['required', 'integer', 'min:1']])['group_id'];
        $form = self::arrangements($request, new StoreEventRequest, [
            'name' => self::text($request, 'title'),
            'body' => self::text($request, 'body'),
            ...array_filter($request->only(['format']), fn (mixed $value): bool => $value !== null),
        ], ['open_date_comment', 'area']);
        self::refuseLateDeadline($form['open_date'], $form['application_deadline'] ?? null);

        $group = Group::find($groupId);

        try {
            $event = $group === null ? null : $create($member, $group, new GroupEventFormData(
                name: $form['name'],
                body: $form['body'],
                open_date: $form['open_date'],
                open_date_comment: $form['open_date_comment'] ?? '',
                area: $form['area'] ?? '',
                application_deadline: $form['application_deadline'] ?? null,
                capacity: isset($form['capacity']) ? (int) $form['capacity'] : null,
                format: isset($form['format']) ? BodyFormat::from($form['format']) : null,
                open_time: $form['open_time'] ?? null,
                slots: SlotData::listOf($form['slots'] ?? []),
                accepts_waiting: isset($form['accepts_waiting']) ? (bool) $form['accepts_waiting'] : null,
            ));
        } catch (GroupEventActionException|QueryException $e) {
            // The group may go between the check and the write, which its foreign key then refuses.
            if ($e instanceof QueryException && Group::whereKey($groupId)->exists()) {
                throw $e;
            }
            $event = null;
        }

        return $event === null ? $this->refused() : Response::structured(['event' => McpGroupEventSerializer::arranged($event)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()->description('The group, as list-events or list-talk-rooms reports it in groupId.'),
            'title' => $schema->string()->required()->description('What the event is called.'),
            'body' => $schema->string()->required()->description('What it is about.'),
            'format' => $schema->string()->enum([BodyFormat::Plain->value, BodyFormat::Markdown->value])->default(BodyFormat::Plain->value)
                ->description('How the body is read: plain leaves it as typed, markdown renders it.'),
            ...self::arrangementArguments($schema, creating: true),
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
