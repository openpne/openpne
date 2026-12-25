<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Calls;

/** What someone did that called an AI account. */
enum CallAct: string
{
    case Wrote = 'wrote';
    case Reacted = 'reacted';
    /** In a poll of the account's own. */
    case Voted = 'voted';
}
