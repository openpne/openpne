<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Support\SurfaceResolver;

/**
 * Hides a Classic-only admin screen when the install is modern_only, where its settings have no
 * effect. Filament consults canAccess() for navigation and direct-URL authorization alike, so a
 * bookmarked URL is refused too.
 */
trait HiddenWhenModernOnly
{
    public static function canAccess(): bool
    {
        // The base authorization still applies: this trait only adds the modern_only restriction.
        return parent::canAccess() && SurfaceResolver::classicAvailable();
    }
}
