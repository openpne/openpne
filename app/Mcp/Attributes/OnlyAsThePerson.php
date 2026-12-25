<?php

declare(strict_types=1);

namespace App\Mcp\Attributes;

use Attribute;

/**
 * The tool is offered only where the token speaks for a person, never for an AI account: what it does is
 * counted among what the members want (docs/internals/mcp.md, "Acting for the person").
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class OnlyAsThePerson {}
