<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

enum DecisionResult
{
    case Done;
    case NotWaiting;
    case ChangedSinceShown;
}
