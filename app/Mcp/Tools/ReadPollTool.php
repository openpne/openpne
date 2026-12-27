<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Polls\PollHost;
use App\Features\Polls\Queries\PollReader;
use App\Features\Polls\Queries\PollVoters;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Mcp\Card\CardNote;
use App\Mcp\Card\PostCard;
use App\Models\Poll;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-poll')]
#[Title('Read a poll')]
#[Description('One poll as it stands now: its question, its choices with their counts, whether it has ended, where it was made and, only in a poll that shows names, who chose what. Reads any poll whose post you may read. A link ending in /polls/ and a number, in a body, is a poll with that id, and list-polls finds one, where you have it. vote-in-poll votes and post-poll makes one, where you have them; no tool ends one.')]
#[IsReadOnly]
#[RendersApp(PostCard::class)]
class ReadPollTool extends PollTool
{
    public function handle(Request $request, PollVoters $voters): Response|ResponseFactory
    {
        $validated = $request->validate(['poll_id' => ['required', 'integer', 'min:1']]);
        $member = $this->member($request);

        $poll = Poll::query()->with(PollReader::withPosts())->find((int) $validated['poll_id']);
        if ($poll === null || ! PollHost::canView($poll, $member)) {
            return $this->refused();
        }

        return Response::structured([
            'poll' => McpPollSerializer::detail($poll, $member, $poll->shows_names ? $voters($poll) : null),
        ])->withMeta(CardNote::forPolls($member, collect([$poll])));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'poll_id' => $schema->integer()->min(1)->required()
                ->description('The poll, as a message, a comment, a diary or a topic reports it in poll.pollId, as list-polls does in pollId, or as the number at the end of its link.'),
        ];
    }
}
