<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Support\Feature;

abstract class GroupTopicTool extends McpTool
{
    protected const REFUSED = 'No such group or topic — or it is not yours to read.';

    /** Bytes, not characters: the TEXT column's own size, which MySQL enforces at insert time. */
    protected const BODY_MAX_BYTES = 65535;

    public function features(): array
    {
        return [Feature::GroupTopic];
    }
}
