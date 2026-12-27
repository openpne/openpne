<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/** Which realm (member or admin) a request belongs to, by path: the one predicate, so no two realm-dependent behaviors disagree. */
final class AdminRealm
{
    public static function matches(Request $request): bool
    {
        return $request->is('admin', 'admin/*');
    }

    /** False for a URL off this site's root, the host and an install's subpath included. */
    public static function matchesUrl(string $url): bool
    {
        $root = url('/').'/';

        return str_starts_with($url, $root) && self::matches(Request::create('/'.substr($url, strlen($root))));
    }
}
