<?php

declare(strict_types=1);

namespace App\Features\Polls\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A member's answer changed: given, moved or taken back. */
class PollVoted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $pollId,
        public readonly int $voterId,
    ) {}
}
