<?php

namespace App\Support\Stream;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class StreamRequest
{
    public const PARAM = 'before';

    /** How many rows the reader had open, sent by a page restored from history (docs/internals/ordering.md, "Keyset and offset"). */
    public const HELD_ROWS = 'X-Stream-Held-Rows';

    /** What one answer gives back at most: a reader further down lands at the last of these. */
    public const MOST_HELD_ROWS = 200;

    /** A malformed cursor reads as the head of the stream; only the MCP realm refuses one. */
    public static function before(Request $request): ?StreamCursor
    {
        return StreamCursor::tryParse($request->query(self::PARAM));
    }

    /** As many rows as the reader had open, so that Back does not shorten the list under them; a page further down is a page. */
    public static function rows(Request $request, int $perPage): int
    {
        return max($perPage, self::held($request));
    }

    /** The rows a restored page held; 0 for any other request. */
    public static function held(Request $request): int
    {
        return $request->query(self::PARAM) === null ? max(0, min((int) $request->header(self::HELD_ROWS), self::MOST_HELD_ROWS)) : 0;
    }

    /** A bookmarked `?page=N` from before the list became a stream is sent on without `page`; `?page=1` is left alone. */
    public static function legacyPageRedirect(Request $request): ?RedirectResponse
    {
        $page = $request->query('page');
        if ($page === null || $page === '1') {
            return null;
        }

        $query = Arr::except($request->query(), 'page');

        // Relative, so the Location never repeats a forwarded host.
        return new RedirectResponse('/'.ltrim($request->getBaseUrl().$request->getPathInfo(), '/').($query === [] ? '' : '?'.Arr::query($query)));
    }
}
