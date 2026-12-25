<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ChecksWhoMayBeWrittenTo;
use App\Support\Feature;

abstract class DirectMessageTool extends McpTool
{
    use ChecksWhoMayBeWrittenTo;

    protected const REFUSED = 'No such conversation, member or message — or it is not yours to read.';

    public function features(): array
    {
        return [Feature::DirectMessage];
    }

    public function readsMessages(): bool
    {
        return true;
    }
}
