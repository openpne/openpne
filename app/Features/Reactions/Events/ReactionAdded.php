<?php

declare(strict_types=1);

namespace App\Features\Reactions\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class ReactionAdded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $reactionId,
        public readonly string $reactableType,
        public readonly int $reactableId,
        public readonly int $reactorId,
    ) {}
}
