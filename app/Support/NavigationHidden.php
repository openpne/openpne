<?php

declare(strict_types=1);

namespace App\Support;

/** Why the renderer leaves a navigation item out. */
enum NavigationHidden
{
    /** The link leads to no page, so the item stays hidden until it is edited. */
    case BrokenLink;

    /** The page exists; switching its feature on brings the item back. */
    case FeatureOff;
}
