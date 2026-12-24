<?php

declare(strict_types=1);

namespace App\Admin\System;

use App\Admin\Screen;
use App\Services\GadgetService;
use App\Services\NavigationService;
use App\Services\SnsSettingService;
use App\Services\TermService;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Artisan;

/**
 * One-click clear of the admin-managed caches (SNS settings, %term% overrides, navigation, gadgets)
 * plus compiled Blade views, for when an admin change isn't showing on the site. Deliberately narrow:
 * it never runs a blanket `cache:clear` (the app may share its cache store with sessions) and leaves
 * framework config/route caches to deploys.
 */
final class CacheTools extends Screen
{
    protected static int $navigationSort = 1;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedArrowPath;

    public static function getNavigationLabel(): string
    {
        return __('Cache');
    }

    public static function getNavigationGroup(): string
    {
        return __('System');
    }

    /** @return array<string, mixed> */
    public function toProps(): array
    {
        return $this->head();
    }

    public function clear(): void
    {
        app(SnsSettingService::class)->clearCache();
        app(TermService::class)->clearCache();
        app(NavigationService::class)->clearCache();
        app(GadgetService::class)->clearCache();
        Artisan::call('view:clear');
    }
}
