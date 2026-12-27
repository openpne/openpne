<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Http\Requests\Reactions\StoreReactionRequest;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('remove-reaction')]
#[Title('Take back a reaction')]
#[Description('Take your own emoji off a diary, a timeline post, a topic, an event, or a comment on one of them. Removing one you do not hold changes nothing. Answers with the reactions as they now stand. For a talk message, use remove-talk-reaction.')]
#[IsIdempotent]
#[Writes]
#[Spends(MemberBudget::Reaction)]
#[AsMember]
class RemoveReactionTool extends ReactionTool
{
    public function handle(Request $request, RemoveReaction $remove, ReactionAggregates $reactions): Response|ResponseFactory
    {
        return $this->react($request, $reactions, $remove(...), StoreReactionRequest::removeRules()['emoji']);
    }

    protected function emojiSchema(JsonSchema $schema): Type
    {
        return $schema->string()->required()
            ->description('The emoji to take back, as the reading tools report it.');
    }
}
