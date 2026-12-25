<?php

declare(strict_types=1);

namespace App\Mcp\Attributes;

use App\Support\MemberBudget;
use Attribute;

/** A call counts against what the member may do in a minute, together with the same act on the screens (McpTool::budgets()). */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Spends
{
    public function __construct(public MemberBudget $budget) {}
}
