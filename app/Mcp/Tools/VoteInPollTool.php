<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Polls\Actions\CastVote;
use App\Features\Polls\Exceptions\PollRefused;
use App\Features\Polls\PollHost;
use App\Features\Polls\Queries\PollReader;
use App\Features\Polls\Queries\PollVoters;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\OnlyAsThePerson;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Models\Poll;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('vote-in-poll')]
#[Title('Vote in a poll')]
#[Description('Choose an answer in a poll, or take your choice back, as you. Where a poll takes one answer, choosing another moves your vote. The poll may show who chose what, and it is counted as what the member wants, so vote only for what they have said. Answers with the poll as it then stands.')]
#[IsIdempotent]
#[IsDestructive(false)]
#[Writes]
#[Spends(MemberBudget::Reaction)]
#[AsMember]
#[OnlyAsThePerson]
class VoteInPollTool extends PollTool
{
    public function handle(Request $request, CastVote $cast, PollVoters $voters): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $validated = $request->validate([
            'poll_id' => ['required', 'integer', 'min:1'],
            'option_id' => ['required', 'integer', 'min:1'],
            'chosen' => ['sometimes', 'boolean'],
        ]);
        $find = fn (): ?Poll => Poll::query()->with(PollReader::withPosts())->find((int) $validated['poll_id']);
        $poll = $find();

        if ($poll === null || ! PollHost::canVote($poll, $member)) {
            return $this->refused();
        }

        try {
            if (! $cast($member, $poll, (int) $validated['option_id'], (bool) ($validated['chosen'] ?? true))) {
                return Response::error(__('This poll has ended.'));
            }
        } catch (PollRefused) {
            // Gone meanwhile, or an answer of another poll.
            return $this->refused();
        }

        // Read again: others may have voted meanwhile, and the poll may have gone.
        $poll = $find();

        return $poll === null ? $this->refused() : Response::structured([
            'poll' => McpPollSerializer::detail($poll, $member, $poll->shows_names ? $voters($poll) : null),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'poll_id' => $schema->integer()->min(1)->required()->description('The poll, as the reading tools report it in pollId.'),
            'option_id' => $schema->integer()->min(1)->required()->description('The answer, as the poll reports it in optionId.'),
            'chosen' => $schema->boolean()->default(true)->description('false takes your vote for this answer back.'),
        ];
    }
}
