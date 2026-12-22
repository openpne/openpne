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

    /**
     * For a form that can stand on any page: `return` names the page it is on, since one opened by a mailed
     * link sends no Referer and is not the session's previous URL.
     */
    public static function namedOr(Request $request, string $fallback): string
    {
        $page = $request->input('return');

        return self::ownUrl($page) ? $page : self::or($request, $request->session()->previousUrl() ?? $fallback);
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
