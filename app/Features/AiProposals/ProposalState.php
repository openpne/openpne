<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

enum ProposalState: string
{
    case Waiting = 'waiting';
    case Approved = 'approved';
    case Declined = 'declined';
}
