<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Admin\AiProposals\ProposalsScreen;
use App\Features\AiProposals\Actions\MakeProposal;
use App\Models\AiProposal;
use App\Support\Utf8;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/** What the tools that make a proposal share (docs/internals/ai-proposals.md). */
trait Proposes
{
    public function limits(): array
    {
        return ['proposals waiting at once' => MakeProposal::MAX_WAITING, 'proposals in 24 hours' => MakeProposal::MAX_DAILY];
    }

    protected static function answer(AiProposal $proposal): ResponseFactory
    {
        return Response::structured([
            'proposalId' => $proposal->id,
            'state' => $proposal->state->value,
            'expiresAt' => $proposal->expires_at->toIso8601String(),
            'reviewUrl' => ProposalsScreen::getUrl(),
        ]);
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'proposalId' => $schema->integer()->required(),
            'state' => $schema->string()->required(),
            'expiresAt' => $schema->string()->required()->description('When it lapses unanswered.'),
            'reviewUrl' => $schema->string()->required()->description('Where an administrator answers it. For the person: the site itself tells nobody of a proposal.'),
        ];
    }

    /** One line, without the characters that reorder, hide or imitate text. */
    protected static function plain(string $text): string
    {
        $text = (string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', Utf8::scrub($text));

        return Str::trim((string) preg_replace('/[\p{Cf}\p{Co}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0100}-\x{E01EF}]+/u', '', $text));
    }
}
