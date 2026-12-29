<?php

declare(strict_types=1);

namespace App\Admin\System;

use App\Admin\Screen;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\SiteLayout;
use App\SiteReport\SiteReport;

/**
 * The report of `openpne:report` for an administrator without a shell: what needs a program, the files' modes or the web is
 * left out, as on the dashboard.
 */
final class SiteReportScreen extends Screen
{
    protected static int $navigationSort = 4;

    public static function getNavigationLabel(): string
    {
        return __('Report for an AI');
    }

    public static function getNavigationGroup(): string
    {
        return __('Site administration');
    }

    public static function slug(): string
    {
        return 'site-report';
    }

    /** @return array<string, mixed> */
    public function toProps(): array
    {
        $check = app(SettingsCheck::class);

        return [
            ...$this->head(),
            'report' => app(SiteReport::class, ['layout' => SiteLayout::of(app())])->render(
                array_values(array_filter([$check->environment(), $check->debug(), $check->appUrl(), $check->siteName(), $check->administratorAddress(), $check->queue(), $check->mail()])),
                app()->getLocale() === 'ja' ? 'ja' : 'en',
            ),
        ];
    }
}
