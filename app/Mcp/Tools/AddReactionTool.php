<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Http\Requests\Reactions\StoreReactionRequest;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Tools\Concerns\OffersEmoji;
use App\Support\MemberBudget;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('add-reaction')]
#[Title('React to a post')]
#[Description('Put an emoji on a diary, a timeline post, a topic, an event, or a comment on one of them, as you. Its author may see it in their notifications, without a mail or a push. Adding one you already hold changes nothing. Answers with the reactions as they now stand. For a talk message, use add-talk-reaction.')]
#[IsIdempotent]
#[IsDestructive(false)]
#[Writes]
#[Spends(MemberBudget::Reaction)]
#[AsMember]
class AddReactionTool extends ReactionTool
{
    use OffersEmoji;

    public function handle(Request $request, AddReaction $add, ReactionAggregates $reactions): Response|ResponseFactory
    {
        return $this->react($request, $reactions, $add(...), (new StoreReactionRequest)->rules()['emoji']);
    }
}
