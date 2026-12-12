<?php

namespace App\Support;

use Illuminate\Http\Request;

/** The way back to the page a form was on, in place of back() and url()->previous(), which follow a Referer to any site. */
final class SameOriginReferer
{
    public static function or(Request $request, string $fallback): string
    {
        $referer = $request->headers->get('referer');
        $root = rtrim(url('/'), '/');
        if (! is_string($referer) || ! str_starts_with($referer, $root)) {
            return $fallback;
        }

        return in_array(substr($referer, strlen($root), 1), ['', '/', '?', '#'], true) ? $referer : $fallback;
    }
}
