<?php

namespace App\Http\Middleware;

use App\Support\Utf8;
use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/**
 * Replaces malformed UTF-8 in a request's input with U+FFFD. MySQL and MariaDB refuse such bytes while SQLite
 * stores them, and text holding them cannot be encoded as JSON. Not `?`, which an email address may hold: the result
 * would pass for an address nobody typed. A NUL byte goes the same way: PHP's date functions throw on one.
 */
class ScrubMalformedInput extends TransformsRequest
{
    /** Hashed as sent and never shown again, so nothing is gained by changing one. */
    private const AS_SENT = ['current_password', 'password', 'password_confirmation'];

    protected function transform($key, $value)
    {
        return is_string($value) && ! in_array($key, self::AS_SENT, true) ? self::scrub($value) : $value;
    }

    public static function scrub(string $text): string
    {
        return str_replace("\0", "\u{FFFD}", Utf8::scrub($text));
    }
}
