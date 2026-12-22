<?php

namespace App\Support;

use Illuminate\Http\Request;

/** The way back to the page a form was on, in place of back() and url()->previous(), which follow a Referer to any site. */
final class SameOriginReferer
{
    public static function or(Request $request, string $fallback): string
    {
        $referer = $request->headers->get('referer');

        return self::ownUrl($referer) ? $referer : $fallback;
    }

    /** @phpstan-assert-if-true string $url */
    public static function ownUrl(mixed $url): bool
    {
        $root = rtrim(url('/'), '/');

        return is_string($url)
            && str_starts_with($url, $root)
            && in_array(substr($url, strlen($root), 1), ['', '/', '?', '#'], true);
    }
}
