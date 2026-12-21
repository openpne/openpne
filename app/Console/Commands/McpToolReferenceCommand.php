<?php

namespace App\Console\Commands;

use App\Mcp\ToolReference;
use Illuminate\Console\Command;

/**
 * See docs/internals/mcp.md, "Tools".
 */
class McpToolReferenceCommand extends Command
{
    protected $signature = 'openpne:mcp:tool-reference';

    protected $description = 'Write docs/mcp-tools.md from the MCP tool definitions';

    public function handle(ToolReference $reference): int
    {
        file_put_contents(base_path(ToolReference::PATH), $reference->render());

        $this->info('Wrote '.ToolReference::PATH.'.');

        return self::SUCCESS;
    }
}
