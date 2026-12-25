<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\AiProposals\ProposalState;
use App\Mcp\Attributes\AsMember;
use App\Models\AiProposal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-proposals')]
#[Title('List your proposals')]
#[Description('For an AI account an administrator lets propose. Your latest proposals, and what became of each: waiting, approved, declined or expired. What was declined says how this site judges; propose less of its kind.')]
#[IsReadOnly]
#[AsMember]
class ListProposalsTool extends McpTool
{
    private const SHOWN = 50;

    public function onlyOnceLet(): bool
    {
        return true;
    }

    public function limits(): array
    {
        return ['proposals listed' => self::SHOWN];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $proposals = AiProposal::query()->where('proposer_id', $this->member($request)->getKey())->orderByDesc('id')->limit(self::SHOWN)->get();

        return Response::structured(['proposals' => $proposals->map(static fn (AiProposal $proposal): array => [
            'proposalId' => $proposal->id,
            'action' => $proposal->action->value,
            'memberId' => $proposal->member_id,
            'posts' => array_map(static fn (array $post): array => ['postType' => $post['type'], 'postId' => $post['id'], 'quote' => $post['quote']], $proposal->posts),
            'category' => $proposal->category->value,
            'explanation' => $proposal->explanation,
            'state' => $proposal->state === ProposalState::Waiting && $proposal->expires_at->isPast() ? 'expired' : $proposal->state->value,
            'proposedAt' => $proposal->created_at->toIso8601String(),
        ])->all()]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['proposals' => $schema->array()->required()->items($schema->object([
            'proposalId' => $schema->integer()->required(),
            'action' => $schema->string()->required()->description('delete-post or stop-login.'),
            'memberId' => $schema->integer()->nullable()->required()->description('Whose post, or whose login.'),
            'posts' => $schema->array()->required()->items($schema->object(['postType' => $schema->string()->required(), 'postId' => $schema->integer()->required(), 'quote' => $schema->string()->nullable()->required()])),
            'category' => $schema->string()->required(),
            'explanation' => $schema->string()->nullable()->required()->description('What you wrote. Null once it is answered, and so are the quotes.'),
            'state' => $schema->string()->required()->description('waiting, approved, declined or expired.'),
            'proposedAt' => $schema->string()->required(),
        ]))];
    }
}
