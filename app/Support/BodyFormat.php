<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Op3 marks a body upgraded from OpenPNE 3 with its <op:*> decoration; Plain is the default for
 * bodies written here.
 */
enum BodyFormat: string
{
    case Plain = 'plain';

    case Op3 = 'op3';

    case Markdown = 'markdown';

    /** What an author may choose: op3 exists only on bodies migrated from OpenPNE 3. */
    public const AUTHORABLE = [self::Plain->value, self::Markdown->value];

    /** A blank passes this unasked, as Laravel has it: read the answer with tryFrom(), which makes it none. */
    public static function authorable(): In
    {
        return Rule::in(self::AUTHORABLE);
    }
}
