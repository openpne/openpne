<?php

declare(strict_types=1);

namespace App\Support;

use App\Admin\Look\LookScreen;
use App\Features\Diary\DiaryFirstScreen;
use App\Features\GroupTalk\TalkFirstScreen;
use Illuminate\Support\HtmlString;

/**
 * What a phone shows of a page until its scripts have come: the first screen as HTML, out of the props the page is
 * sent with (docs/internals/first-screen.md). Null leaves the page empty until then.
 */
final class FirstScreen
{
    /** By Inertia component. A drawer answers null for what it cannot draw where React will. */
    private const array DRAWERS = [
        'diary/show' => DiaryFirstScreen::class,
        'group/talk/index' => TalkFirstScreen::class,
    ];

    /** @param  array<string, mixed>  $page  the Inertia page: component, props, url */
    public static function of(array $page): ?HtmlString
    {
        $drawer = self::DRAWERS[$page['component']] ?? null;
        // A query opens the page at a place of its own.
        if ($drawer === null || str_contains($page['url'], '?') || request()->is(LookScreen::PREVIEW_PATH) || self::mayBeWrittenInto()) {
            return null;
        }
        // Through JSON, as the browser gets them: arrays all the way down, and nothing the member is not sent.
        $props = json_decode((string) json_encode($page['props']), true);
        if (! is_array($props) || ($props['auth']['user'] ?? null) === null || self::standsAbove($props)) {
            return null;
        }

        return app($drawer)->draw($props, $page['url']);
    }

    /** Whether a site's own script may look for the page and put something in it, which would go with the first screen. */
    private static function mayBeWrittenInto(): bool
    {
        return stripos(OperatorContent::modernHead().OperatorContent::modernBodyEnd(), '<script') !== false;
    }

    /**
     * Whether something the frame puts over the page's own content would push that down.
     *
     * @param  array<string, mixed>  $props
     */
    private static function standsAbove(array $props): bool
    {
        return ($props['flash']['status'] ?? null) !== null
            || ($props['flash']['error'] ?? null) !== null
            || ($props['readOnly'] ?? false) === true
            || ($props['passwordHelpNotice'] ?? null) !== null
            || ($props['passwordUnprepared'] ?? false) === true
            || ($props['layoutHooks'] ?? []) !== [];
    }
}
