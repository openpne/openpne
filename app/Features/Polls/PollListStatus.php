<?php

declare(strict_types=1);

namespace App\Features\Polls;

enum PollListStatus: string
{
    case Open = 'open';
    case Ended = 'ended';
    case All = 'all';
}
