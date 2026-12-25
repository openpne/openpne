<?php

namespace App\Listeners\GroupTalk;

use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Live\LiveHub;

class AnnounceGroupMessageToOpenPages
{
    public function __construct(private readonly LiveHub $hub) {}

    public function handleMessagePosted(GroupMessagePosted $event): void
    {
        $this->hub->changed(LiveHub::room((int) $event->message->group_id));
    }
}
