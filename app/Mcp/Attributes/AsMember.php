<?php

declare(strict_types=1);

namespace App\Mcp\Attributes;

use Attribute;

/**
 * The tool is offered only to a token with `mcp:member`, and one that writes only with `mcp:write` as well
 * (McpTool::shouldRegister()). Every tool added since that ability exists carries it.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class AsMember {}
