<?php

declare(strict_types=1);

namespace App\Support;

/** Whether what a member wrote may be in the review of a year (docs/internals/home-issues.md, "The year in review"). */
enum LookBackPosts: string
{
    case Shown = 'shown';

    case LeftOut = 'left_out';

    public function label(): string
    {
        return match ($this) {
            self::Shown => 'Include them',
            self::LeftOut => 'Leave them out',
        };
    }
}
