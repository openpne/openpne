<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Support\Feature;

abstract class GroupTopicTool extends McpTool
{
    protected const REFUSED = 'No such group, topic or position — or it is not yours to read.';

    public function shouldRegister(): bool
    {
        return Feature::GroupTopic->enabled();
    }
}
