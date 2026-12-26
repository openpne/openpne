<?php

namespace App\Features\GroupEvent\Events;

use App\Features\GroupEvent\EventArrangements;
use App\Models\GroupEvent;
use App\Models\Member;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class EventArrangementsChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly GroupEvent $event,
        public readonly Member $editor,
        public readonly EventArrangements $previous,
        /** @var list<int> the members the same edit gave a place to, whose own notice says when and where */
        public readonly array $seated = [],
    ) {}
}
