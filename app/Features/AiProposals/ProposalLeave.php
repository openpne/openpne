<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

/** What an administrator lets an AI account propose about, each given apart (docs/internals/ai-proposals.md, "Who proposes"). */
enum ProposalLeave: string
{
    /** Its value is the column of `members` that holds since when. */
    case Posts = 'proposes_since';
    case Settings = 'proposes_settings_since';
}
