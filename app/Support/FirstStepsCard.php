<?php

declare(strict_types=1);

namespace App\Support;

/** Whether a new member's home still offers what to do first. */
enum FirstStepsCard: string
{
    case Shown = 'shown';

    case Dismissed = 'dismissed';
}
