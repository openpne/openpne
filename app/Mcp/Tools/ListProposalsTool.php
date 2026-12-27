<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Admin\AiProposals\ProposalsScreen;
use App\Features\AiProposals\ProposableSetting;
use App\Features\AiProposals\ProposalAction;
use App\Features\AiProposals\ProposalLeave;
use App\Features\AiProposals\ProposalState;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\WithSettingsOnly;
use App\Models\AiProposal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-proposals')]
#[Title('List your proposals')]
#[Description('For an AI account an administrator lets propose. Your latest proposals, and what became of each: waiting, approved, declined or expired. What was declined says how this site judges; propose less of its kind. You cannot take one back: where the person no longer wants it, an administrator declines it at reviewUrl, or it lapses at expiresAt, and nothing on the site has changed.')]
#[IsReadOnly]
#[AsMember]
#[WithSettingsOnly]
class ListProposalsTool extends McpTool
{
    private const SHOWN = 50;

    public function leaves(): array
    {
        return ProposalLeave::cases();
    }

    public function limits(): array
    {
        return ['proposals listed' => self::SHOWN];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $member = $this->member($request);
        if (($refused = $this->refuseMissingLeave($member)) !== null) {
            return $refused;
        }
        // A fuller connection of the same account can have quoted a member in what it wrote.
        $words = ! self::reachesSettingsOnly();
        $proposals = AiProposal::query()->where('proposer_id', $member->getKey())
            // Those about posts quote them and name members.
            ->when(! $words, static fn (Builder $q): Builder => $q->where('action', ProposalAction::ChangeSetting))
            ->orderByDesc('id')->limit(self::SHOWN)->get();

        return Response::structured(['proposals' => $proposals->map(static fn (AiProposal $proposal): array => [
            'proposalId' => $proposal->id,
            'action' => $proposal->action->value,
            'memberId' => $proposal->member_id,
            'posts' => array_map(static fn (array $post): array => ['postType' => $post['type'], 'postId' => $post['id'], 'quote' => $post['quote']], $proposal->posts),
            'setting' => $proposal->setting === null ? null : [
                'key' => $proposal->setting['key'],
                'value' => ($setting = ProposableSetting::find($proposal->setting['key'])) !== null && ($words || $setting->kind() !== 'text') ? self::short($setting->read($proposal->setting['after'])) : null,
            ],
            'category' => $proposal->action === ProposalAction::ChangeSetting ? null : $proposal->category->value,
            'explanation' => $words ? $proposal->explanation : null,
            'state' => $proposal->state === ProposalState::Waiting && $proposal->expires_at->isPast() ? 'expired' : $proposal->state->value,
            'proposedAt' => $proposal->created_at->toIso8601String(),
            'expiresAt' => $proposal->expires_at->toIso8601String(),
        ])->all(), 'reviewUrl' => ProposalsScreen::getUrl()]);
    }

    private static function short(?string $value): ?string
    {
        return $value === null ? null : Str::limit($value, 200, '…');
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
            'action' => $schema->string()->required()->description('delete-post, stop-login or change-setting.'),
            'memberId' => $schema->integer()->nullable()->required()->description('Whose post, or whose login.'),
            'posts' => $schema->array()->required()->items($schema->object(['postType' => $schema->string()->required(), 'postId' => $schema->integer()->required(), 'quote' => $schema->string()->nullable()->required()])),
            'setting' => $schema->object(['key' => $schema->string()->required(), 'value' => $schema->string()->nullable()->required()->description('What you proposed; a long text is cut, and any text is null over a connection for the settings alone.')])->nullable()->required()->description('For change-setting.'),
            'category' => $schema->string()->nullable()->required()->description('Null for a setting.'),
            'explanation' => $schema->string()->nullable()->required()->description('What you wrote. Null once it is answered, and so are the quotes. Always null over a connection for the settings alone.'),
            'state' => $schema->string()->required()->description('waiting, approved, declined or expired.'),
            'proposedAt' => $schema->string()->required(),
            'expiresAt' => $schema->string()->required()->description('When it lapses, or would have, unanswered.'),
        ])), 'reviewUrl' => $schema->string()->required()->description('Where an administrator approves or declines those that wait.')];
    }
}
