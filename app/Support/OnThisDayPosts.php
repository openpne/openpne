<?php

declare(strict_types=1);

namespace App\Support;

/** Whether what a member wrote may come back on the front page years later (docs/internals/home-issues.md, "On this day"). */
enum OnThisDayPosts: string
{
    case Shown = 'shown';

    case LeftOut = 'left_out';

    public function label(): string
    {
        return match ($this) {
            self::Shown => 'Show them',
            self::LeftOut => 'Do not show them',
        };
    }
}
