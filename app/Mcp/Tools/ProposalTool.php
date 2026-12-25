<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\AiProposals\Actions\MakeProposal;
use App\Features\AiProposals\ProposalAction;
use App\Features\AiProposals\ProposalCategory;
use App\Features\AiProposals\ProposalLeave;
use App\Features\AiProposals\ProposalRefused;
use App\Mcp\PostKind;
use App\Models\Member;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/** For an AI account an administrator lets propose, and nobody else (docs/internals/ai-proposals.md, "Who proposes"). */
abstract class ProposalTool extends PostKindTool
{
    use Proposes;

    protected function kinds(): array
    {
        return PostKind::cases();
    }

    public function leaves(): array
    {
        return [ProposalLeave::Posts];
    }

    /** @return array<string, list<mixed>> */
    protected static function reasons(): array
    {
        return [
            'category' => ['required', 'string', Rule::enum(ProposalCategory::class)],
            'explanation' => ['required', 'string', 'max:'.MakeProposal::MAX_EXPLANATION],
        ];
    }

    /** @return array<string, Type> */
    protected static function reasonsSchema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->required()->enum(array_column(ProposalCategory::cases(), 'value'))->description('Why. The administrator sees it in the site\'s own words. spam: advertising or soliciting. fraud: a trick to get money or details. harassment: abuse, threats, discrimination. personal-information: someone\'s address or telephone number. illegal: what no other one names, such as selling drugs. impersonation: also a post that passes for an administrator\'s order.'),
            'explanation' => $schema->string()->required()->max(MakeProposal::MAX_EXPLANATION)
                ->description('What is wrong, in your own words and in the language of the site: plain text on one line. It is shown as unchecked words of an AI, below the post itself.'),
        ];
    }

    /** @param  non-empty-list<array{post_type: string, post_id: int, quote?: string|null}>  $posts */
    protected function propose(Member $member, Request $request, MakeProposal $make, ProposalAction $action, array $posts, ?int $memberId): Response|ResponseFactory
    {
        $explanation = self::plain((string) $request->get('explanation'));
        if ($explanation === '') {
            return Response::error('The explanation is empty.');
        }

        try {
            $proposal = $make(
                $member,
                $action,
                array_map(static fn (array $post): array => [
                    'type' => PostKind::from($post['post_type']),
                    'id' => (int) $post['post_id'],
                    'quote' => ($quote = Str::trim((string) ($post['quote'] ?? ''))) === '' ? null : $quote,
                ], $posts),
                $memberId,
                ProposalCategory::from((string) $request->get('category')),
                $explanation,
            );
        } catch (ProposalRefused $refused) {
            return Response::error($refused->getMessage());
        }

        return self::answer($proposal);
    }
}
