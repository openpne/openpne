<?php

declare(strict_types=1);

namespace App\Features\DirectMessage;

use App\Support\LineBreaks;

/** The words of a direct message written as a chat. The mailbox forms have OpenPNE 3's own rules, and no limit but the column's. */
final class ChatBody
{
    /**
     * Code points, not bytes: `max` measures a string with mb_strlen, the unit JavaScript's
     * Array.from() agrees with. Well inside the TEXT column even at four bytes a point.
     */
    public const MAX = 5000;

    public static function normalize(string $body): string
    {
        return LineBreaks::toLf($body);
    }
}
