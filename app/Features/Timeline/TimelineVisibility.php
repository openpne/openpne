<?php

namespace App\Features\Timeline;

use App\Support\Visibility;
use App\Support\VisibilityChoices;
use Illuminate\Validation\Rules\Enum;

/**
 * Single source for the form options and the request validation rule so the two cannot drift. Never the web-public
 * tier: no timeline page opens for a guest (docs/internals/timeline.md, "Who may read one"). An edit changes only a
 * post's words, so no form here re-posts a stored audience and the sticky current its siblings take has no call site.
 */
final class TimelineVisibility
{
    /** @return list<Visibility> */
    public static function options(): array
    {
        return VisibilityChoices::offered(allowsWebPublic: false);
    }

    /** Validation rule restricting visibility to the audiences options() offers. */
    public static function rule(): Enum
    {
        return VisibilityChoices::rule(self::options());
    }
}
