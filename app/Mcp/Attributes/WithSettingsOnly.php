<?php

declare(strict_types=1);

namespace App\Mcp\Attributes;

use Attribute;

/**
 * The tool is offered to a token that reaches the settings alone (`mcp:settings`) as well. Its answers may hold nothing a
 * member wrote or that says who the members are, whatever else the account may do (docs/internals/mcp.md, "Tokens and abilities").
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class WithSettingsOnly {}
