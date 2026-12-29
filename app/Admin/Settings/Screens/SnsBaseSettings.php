<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Http\SurfaceModeController;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use App\Support\SiteMail;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;

/** The surface mode stands apart from the form and is switched on its own ({@see SurfaceModeController}), so a save here never writes it. */
final class SnsBaseSettings extends SettingsScreen
{
    protected static int $navigationSort = 1;

    public static function getNavigationGroup(): string
    {
        return __('Whole site');
    }

    public static function getNavigationLabel(): string
    {
        return __('Basic SNS settings');
    }

    public static function groups(): array
    {
        return [SettingGroup::Base];
    }

    public function note(): string
    {
        if (! SiteMail::enabled()) {
            return __('The SNS name and title, and the surface mode: whether the site serves the Classic screens, the Modern screens or both.');
        }

        return __('The SNS name, title and administrator email address, and the surface mode: whether the site serves the Classic screens, the Modern screens or both.');
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::text(SnsSettingKey::SnsName)->storedByAnySave(),
                SettingField::text(SnsSettingKey::SnsTitle)->help(__('Shown in the tab of the browser. Left empty, the SNS name is shown.')),
                ...SiteMail::enabled() ? [SettingField::text(SnsSettingKey::AdminMailAddress)
                    ->help(__('Receives the notices to the administrator, such as of a withdrawal. The mail of the site is sent from it too, unless the server sets another sender.'))] : [],
            ),
        ];
    }

    public function component(): string
    {
        return 'base-settings';
    }

    public function places(): array
    {
        return [...parent::places(), [
            'label' => SnsSettingKey::SurfaceMode->label(),
            'url' => self::getUrl().'#'.SnsSettingKey::SurfaceMode->value,
            'words' => implode(' ', array_map(static fn (SurfaceMode $mode): string => __($mode->label()), SurfaceMode::cases())),
        ]];
    }

    protected function extraProps(): array
    {
        // Past every cache tier: the switch goes through only while this is what is stored.
        $stored = app(SnsSettingService::class)->stored(SnsSettingKey::SurfaceMode);
        $current = SnsSettingKey::SurfaceMode->decode($stored);

        return [
            'surfaceMode' => [
                'name' => SnsSettingKey::SurfaceMode->value,
                'label' => SnsSettingKey::SurfaceMode->label(),
                'url' => route('admin.surface_mode'),
                'stored' => $stored,
                'current' => $current->value,
                'modes' => array_map(static fn (SurfaceMode $mode): array => [
                    'value' => $mode->value,
                    'label' => __($mode->label()),
                    'description' => __($mode->description()),
                    'notes' => $mode === $current ? [] : array_map(static fn (string $note): string => __($note), $mode->switchNotes($current)),
                ], [SurfaceMode::ClassicDefault, SurfaceMode::ModernDefault, SurfaceMode::ModernOnly, SurfaceMode::ClassicOnly]),
            ],
        ];
    }
}
