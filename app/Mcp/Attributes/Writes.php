<?php

declare(strict_types=1);

namespace App\Mcp\Attributes;

use Attribute;

/** The tool asks for `mcp:write` before it reads its arguments (McpTool::refuseMissingWrite()). */
#[Attribute(Attribute::TARGET_CLASS)]
final class Writes {}
