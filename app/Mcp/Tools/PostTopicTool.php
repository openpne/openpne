<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Group\GroupPlace;
use App\Features\GroupTopic\Actions\CreateTopic;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Rules\MaxBytes;
use App\Support\BodyFormat;
use App\Support\Feature;
use App\Support\MemberBudget;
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
#[Description('Start a topic on the board of a group you belong to, as you. The group\'s members are notified. Some groups let only their administrator start one. A stretch of the group\'s talk can be kept this way: write it up and name its first and last message, and the topic and the talk then link to each other. Keep what others said in talk to a topic of the same group, whose readers are the same.')]
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class PostTopicTool extends GroupTopicTool
{
    protected const REFUSED = 'No such group or topic, or no such message in the group\'s talk — or it is not yours to read.';

    private const array TALK = ['first_talk_message_id' => true, 'last_talk_message_id' => true];

    public function handle(Request $request, CreateTopic $create): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        self::refuseImages($request);

        /** @var array{group_id: int, title: string, body: string, format?: string, first_talk_message_id?: int, last_talk_message_id?: int} $validated */
        $validated = Validator::make(
            [
                'group_id' => $request->get('group_id'),
                'title' => self::text($request, 'title'),
                'body' => self::text($request, 'body'),
                ...array_filter($request->only(['format', 'first_talk_message_id', 'last_talk_message_id']), fn (mixed $value): bool => $value !== null),
            ],
            [
                'group_id' => ['required', 'integer', 'min:1'],
                'title' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
                'body' => ['required', 'string', new MaxBytes(self::BODY_MAX_BYTES)],
                'format' => ['string', Rule::in([BodyFormat::Plain->value, BodyFormat::Markdown->value])],
                'first_talk_message_id' => ['integer', 'min:1', 'required_with:last_talk_message_id'],
                'last_talk_message_id' => ['integer', 'min:1', 'required_with:first_talk_message_id'],
            ],
        )->validate();

        $group = Group::find((int) $validated['group_id']);
        $talk = array_map('intval', array_intersect_key($validated, self::TALK));
        if ($talk !== [] && ($group === null || ! self::inTalk($group, $member, $talk))) {
            return $this->refused();
        }

        try {
            $topic = $group === null ? null : $create($member, $group, new GroupTopicFormData(
                name: $validated['title'],
                body: $validated['body'],
                format: isset($validated['format']) ? BodyFormat::from($validated['format']) : null,
                talkFromId: $talk['first_talk_message_id'] ?? null,
                talkToId: $talk['last_talk_message_id'] ?? null,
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

    /** @param array<string, int> $ids */
    private static function inTalk(Group $group, Member $member, array $ids): bool
    {
        return GroupPlace::openSections($group, $member)['talk']
            && GroupMessage::query()->whereBelongsTo($group)->whereKey($ids)->count() === count(array_unique($ids));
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
        return array_diff_key($this->referenceSchema($schema), Feature::GroupTalk->enabled() ? [] : self::TALK);
    }

    /** @return array<string, Type> */
    public function referenceSchema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()->description('The group, as list-topics or list-talk-rooms reports it in groupId.'),
            'title' => $schema->string()->required()->description('The title of the topic.'),
            'body' => $schema->string()->required()->description('What it opens with.'),
            'format' => $schema->string()->enum([BodyFormat::Plain->value, BodyFormat::Markdown->value])->default(BodyFormat::Plain->value)
                ->description('How the body is read: plain leaves it as typed, markdown renders it.'),
            'first_talk_message_id' => $schema->integer()->min(1)->description('The first message of the talk it was made from, by its id in read-talk-messages; the topic links to it. Goes with last_talk_message_id. Only while the site has talk.'),
            'last_talk_message_id' => $schema->integer()->min(1)->description('The last one, which then names the topic; the same id for a single message.'),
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
