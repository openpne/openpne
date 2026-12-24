<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Support\Feature;

abstract class GroupEventTool extends McpTool
{
    protected const REFUSED = 'No such group or event — or it is not yours to read.';

    public function features(): array
    {
        return [Feature::GroupEvent];
    }
}
