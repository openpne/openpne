<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\TalkBody;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\Polls\PollDraft;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Http\Middleware\ScrubMalformedInput;
use App\Http\Requests\Concerns\MentionRules;
use App\Http\Requests\Concerns\PollRules;
use App\Http\Requests\Timeline\StoreReplyRequest;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
use App\Mcp\Tools\Concerns\WritesInAPlace;
use App\Mcp\WritingPlace;
use App\Rules\MaxBytes;
use App\Support\Feature;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('post-poll')]
#[Title('Ask with a poll')]
#[Description('Ask a question with choices that members answer by pressing one: as a message in a group talk, or as a comment on a topic, an event, a diary or a timeline post, as you. It counts as an ordinary message or comment, so the same people are notified. Everyone who may write there may answer, not only the one you ask, so where one person decides, say in body who that is. The question and the choices cannot be changed afterwards. read-poll says how it stands.')]
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class PostPollTool extends McpTool
{
    use WritesInAPlace;

    protected const REFUSED = 'No such place — or it is not yours to write in.';

    private const BODY_MAX_BYTES = 65535;

    /** A direct message takes no poll. */
    private const PLACES = [WritingPlace::TalkRoom, WritingPlace::Topic, WritingPlace::Event, WritingPlace::Diary, WritingPlace::TimelinePost];

    public function features(): array
    {
        return [Feature::Polls];
    }

    public function anyOfFeatures(): array
    {
        return array_map(fn (WritingPlace $place): Feature => $place->feature(), self::PLACES);
    }

    protected function hasSomethingToOffer(): bool
    {
        return self::offered() !== [];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        self::refuseImages($request);

        $to = Validator::make($request->only(['to', 'to_id']), [
            'to' => ['required', 'string', Rule::in(self::values(self::offered()))],
            'to_id' => ['required', 'integer', 'min:1'],
        ])->validate();
        $place = WritingPlace::from($to['to']);

        $options = $request->get('options');
        $poll = PollRules::trimmed([
            'question' => self::text($request, 'question'),
            'options' => is_array($options) ? array_map(fn (mixed $label): mixed => is_string($label) ? ScrubMalformedInput::scrub($label) : $label, $options) : $options,
            ...$request->only(['multiple', 'names', 'closes_at']),
        ]);
        $body = self::text($request, 'body');
        $body = is_string($body) ? MentionRules::normalizeNewlines($body) : $body;

        $validated = Validator::make(['poll' => $poll, 'body' => $body], [
            ...PollRules::rules(),
            'body' => ['nullable', 'string', match ($place) {
                WritingPlace::TalkRoom => 'max:'.TalkBody::MAX,
                WritingPlace::TimelinePost => 'max:'.StoreReplyRequest::BODY_MAX,
                default => new MaxBytes(self::BODY_MAX_BYTES),
            }],
        ], attributes: [
            'poll.question' => 'question', 'poll.options' => 'options', 'poll.options.*' => 'option',
            'poll.multiple' => 'multiple', 'poll.names' => 'names', 'poll.closes_at' => 'closes_at',
        ])->validate();

        // As on the screens, a post written with no words has the question for its body.
        $body = ($validated['body'] ?? '') === '' ? $validated['poll']['question'] : $validated['body'];
        $draft = PollRules::draft($validated);

        try {
            $posted = self::writeIn($member, $place, (int) $to['to_id'], static fn (): array => ['body' => $body, 'poll' => $draft]);
        } catch (GroupTopicActionException|GroupEventActionException|GroupTalkActionException|ModelNotFoundException) {
            // Gone, or closed to the member, between the gate and the write's own check.
            return $this->refused();
        }

        return $posted === null ? $this->refused() : Response::structured(['posted' => [
            'postType' => $place->sentAs()->value,
            'id' => (int) $posted->getKey(),
            'body' => $posted->body,
            'poll' => McpPollSerializer::of($posted, $member),
            'createdAt' => $posted->created_at->toIso8601String(),
        ]]);
    }

    /** @return list<WritingPlace> */
    private static function offered(): array
    {
        return array_values(array_filter(self::PLACES, self::isOpen(...)));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Characters in the question' => PollDraft::MAX_QUESTION,
            'Choices' => PollDraft::MAX_OPTIONS,
            'Characters in a choice' => PollDraft::MAX_LABEL,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return self::arguments($schema, self::offered());
    }

    /**
     * @return array<string, Type>
     */
    public function referenceSchema(JsonSchema $schema): array
    {
        return self::arguments($schema, self::PLACES);
    }

    /**
     * @param  list<WritingPlace>  $places
     * @return array<string, Type>
     */
    private static function arguments(JsonSchema $schema, array $places): array
    {
        $to = $schema->string()->required()->description('Where to ask: in a group\'s talk, or under a post.');

        return [
            'to' => $places === [] ? $to : $to->enum(self::values($places)),
            'to_id' => $schema->integer()->min(1)->required()->description(self::idDescription($places)),
            'question' => $schema->string()->required()->max(PollDraft::MAX_QUESTION),
            'options' => $schema->array()->items($schema->string()->max(PollDraft::MAX_LABEL))->min(PollDraft::MIN_OPTIONS)->max(PollDraft::MAX_OPTIONS)->required()
                ->description('The choices, each different. Nobody can add one, so where none may fit, add a choice that says so.'),
            'body' => $schema->string()->description('What to say above the question, in plain text: what it is about and what follows from each choice. Without it the question stands alone. On a timeline post at most '.StoreReplyRequest::BODY_MAX.' characters.'),
            'multiple' => $schema->boolean()->default(false)->description('Whether a member may choose more than one.'),
            'names' => $schema->boolean()->default(true)->description('Whether members see who chose what. Without names you do not learn it either.'),
            'closes_at' => $schema->string()->description('When answers stop being taken, in ISO 8601 with an offset. Without it the poll stays open until its author, or the owner of the AI account that asked, ends it on the site; in a group that owner cannot see into, nobody but the group\'s administrators can take it away, so give a time there.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['posted' => $schema->object([
            'postType' => $schema->string()->required()->description('What it is called by the tools that take a post_type.'),
            'id' => $schema->integer()->required(),
            'body' => $schema->string()->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            'createdAt' => $schema->string()->required(),
        ])->required()];
    }
}
