<?php

declare(strict_types=1);

namespace App\Features\Reactions;

enum ReactionKind: string
{
    case Emoji = 'emoji';

    /** A short word on a coloured ground, which needs no picture to be made. */
    case Word = 'word';

    case Picture = 'picture';
}
