<?php

declare(strict_types=1);

namespace App\Features\Timeline;

use App\Support\LineBreaks;

/** The words of a post on the timeline and of a reply to one, whichever door they come in by. */
final class TimelineBody
{
    /** Characters, as OpenPNE 3's activity_data.body is string(140). */
    public const MAX = 140;

    /** Before the rules, so that the length counts what was typed. */
    public static function normalize(string $body): string
    {
        return LineBreaks::toLf($body);
    }

    /** @return list<string> */
    public static function rules(): array
    {
        return ['required', 'string', 'max:'.self::MAX];
    }
}
