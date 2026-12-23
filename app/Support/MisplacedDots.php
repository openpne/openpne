<?php

declare(strict_types=1);

namespace App\Support;

/**
 * An address whose local part starts or ends with a dot, or has two in a row: no dot-atom of RFC 5322,
 * though mobile carriers once gave them out (docs/internals/notifications.md, "Recipient addresses").
 */
final class MisplacedDots
{
    /** Only characters a quoted string holds unescaped, so quoting never changes the mailbox named. */
    private const ADDRESS = '/\A(?=\.|[^@]*\.[.@])([a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~-]+)@([^@]+)\z/';

    /** `a..b@example.com` as `"a..b"@example.com`; any other value as it is. */
    public static function quoted(string $address): string
    {
        return preg_replace(self::ADDRESS, '"$1"@$2', $address) ?? $address;
    }
}
