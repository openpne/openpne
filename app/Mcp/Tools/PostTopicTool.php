<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTopic\Actions\CreateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Writes;
use App\Mcp\Tools\Concerns\SpendsMemberBudget;
use App\Models\Group;
use App\Rules\MaxBytes;
use App\Support\BodyFormat;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('post-topic')]
#[Title('Start a topic')]
#[Description('Start a topic on the board of a group you belong to, as you. The group\'s members are notified. Some groups let only their administrator start one.')]
#[Writes]
#[AsMember]
class PostTopicTool extends GroupTopicTool
{
    use SpendsMemberBudget;

    public function handle(Request $request, CreateTopic $create): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }
        if (($throttled = $this->overBudget($member, 'posting', 'mcp-posting', 'posts and changes')) !== null) {
            return $throttled;
        }

        self::refuseImages($request);

        /** @var array{group_id: int, title: string, body: string, format?: string} $validated */
        $validated = Validator::make(
            [
                'group_id' => $request->get('group_id'),
                'title' => self::text($request, 'title'),
                'body' => self::text($request, 'body'),
                ...array_filter($request->only(['format']), fn (mixed $value): bool => $value !== null),
            ],
            [
                'group_id' => ['required', 'integer', 'min:1'],
                'title' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
                'body' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
                'format' => ['string', Rule::in([BodyFormat::Plain->value, BodyFormat::Markdown->value])],
            ],
        )->validate();

        $group = Group::find((int) $validated['group_id']);

        try {
            $topic = $group === null ? null : $create($member, $group, new GroupTopicFormData(
                name: $validated['title'],
                body: $validated['body'],
                format: isset($validated['format']) ? BodyFormat::from($validated['format']) : null,
            ));
        } catch (GroupTopicActionException|QueryException $e) {
            // The group may go between the check and the write, which its foreign key then refuses.
            if ($e instanceof QueryException && Group::whereKey($validated['group_id'])->exists()) {
                throw $e;
            }
            $topic = null;
        }

        return $topic === null ? $this->refused() : Response::structured(['topic' => [
            'topicId' => (int) $topic->getKey(),
            'groupId' => (int) $topic->group_id,
            'title' => $topic->name,
            'createdAt' => $topic->created_at->toIso8601String(),
        ]]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Bytes in the title' => self::BODY_MAX_BYTES, 'Bytes in the body' => self::BODY_MAX_BYTES];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()->description('The group, as list-topics or list-talk-rooms reports it in groupId.'),
            'title' => $schema->string()->required()->description('The title of the topic.'),
            'body' => $schema->string()->required()->description('What it opens with.'),
            'format' => $schema->string()->enum([BodyFormat::Plain->value, BodyFormat::Markdown->value])->default(BodyFormat::Plain->value)
                ->description('How the body is read: plain leaves it as typed, markdown renders it.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['topic' => $schema->object([
            'topicId' => $schema->integer()->required(),
            'groupId' => $schema->integer()->required(),
            'title' => $schema->string()->required(),
            'createdAt' => $schema->string()->required(),
        ])->required()];
    }
}
