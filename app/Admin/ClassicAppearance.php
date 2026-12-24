<?php

declare(strict_types=1);

namespace App\Admin;

use App\Support\SurfaceResolver;

/** For a {@see Screen} whose settings show on the Classic screens alone (docs/internals/classic-compatibility.md, "Design-customization compatibility"). */
trait ClassicAppearance
{
    public static function canAccess(): bool
    {
        return SurfaceResolver::classicAvailable();
    }

    public static function getNavigationGroup(): string
    {
        return __('Appearance (Classic)');
    }

    public function note(): ?string
    {
        return SurfaceResolver::coexists()
            ? __('What you set here applies only to the Classic screens and does not reach phones: every phone visitor gets the Modern screens.')
            : null;
    }
}
