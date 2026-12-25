<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

enum ProposalAction: string
{
    case DeletePost = 'delete-post';
    case StopLogin = 'stop-login';
    case ChangeSetting = 'change-setting';
}
