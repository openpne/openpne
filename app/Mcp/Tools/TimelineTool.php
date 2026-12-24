<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Support\Feature;

abstract class TimelineTool extends McpTool
{
    protected const REFUSED = 'No such timeline post or member — or it is not yours to read.';

    public function features(): array
    {
        return [Feature::Timeline];
    }
}
