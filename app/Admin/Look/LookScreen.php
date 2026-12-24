<?php

declare(strict_types=1);

namespace App\Admin\Look;

use App\Admin\AdminApp;
use App\Admin\Items\Gadgets;
use App\Admin\Screen;
use App\Admin\Settings\Screens\ThemeSettings;
use App\Features\Home\HomeBlocks;
use App\Files\GeneratedIcon;
use App\Services\SnsSettingService;
use App\Support\BrandColor;
use App\Support\FaviconFallback;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Filament\Support\Icons\Heroicon;

/**
 * How the Modern screens look, changed beside a preview of the page itself (docs/internals/look-editor.md). Under
 * classic_only it holds the color and the icon alone, which Classic has too, and no preview.
 */
final class LookScreen extends Screen
{
    public const PREVIEW_PATH = 'admin/look/preview';

    /** Name in the form => setting. */
    public const LOGOS = [
        'square' => SnsSettingKey::BrandLogoFile,
        'squareDark' => SnsSettingKey::BrandLogoDarkFile,
        'wide' => SnsSettingKey::BrandLogoWideFile,
        'wideDark' => SnsSettingKey::BrandLogoWideDarkFile,
    ];

    protected static int $navigationSort = 8;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedSwatch;

    public static function slug(): string
    {
        return 'look';
    }

    public static function getNavigationLabel(): string
    {
        return __('Site look settings');
    }

    public static function getNavigationGroup(): string
    {
        return __('Settings');
    }

    public function note(): ?string
    {
        return match (true) {
            ! SurfaceResolver::modernAvailable() => __('The header logo is set on the Theme page.'),
            SurfaceResolver::classicAvailable() => __('For the Modern screens. The site icon is shown on Classic too.'),
            default => null,
        };
    }

    public function links(): array
    {
        return [ThemeSettings::class];
    }

    /** @return array<string, mixed> */
    public function toProps(): array
    {
        $settings = app(SnsSettingService::class);
        $url = static function (SnsSettingKey $key) use ($settings): ?string {
            $token = (string) $settings->get($key);

            return $token === '' ? null : route('file.public', ['file' => $token]);
        };

        return [
            ...$this->head(),
            'modern' => SurfaceResolver::modernAvailable(),
            'defaultColor' => BrandColor::DEFAULT,
            'generatedIcon' => route('favicon.svg', ['v' => app(GeneratedIcon::class)->urlVersion()]),
            'elsewhere' => SurfaceResolver::coexists()
                ? ['note' => __('For the Modern screens. Classic has its own, set as gadgets.'), 'link' => AdminApp::link(Gadgets::class)]
                : null,
            'saved' => [
                'color' => (string) $settings->get(SnsSettingKey::BrandColor),
                'logos' => [...array_map($url, self::LOGOS), 'icon' => $url(SnsSettingKey::BrandFaviconFile)],
                'makeIcon' => $settings->get(SnsSettingKey::BrandFaviconFallback) === FaviconFallback::Generated,
                'home' => $settings->get(SnsSettingKey::ModernHome)->value,
                'notice' => (string) $settings->get(SnsSettingKey::HomeNotice),
                'blocks' => HomeBlocks::parse((string) $settings->get(SnsSettingKey::HomeBlocks)),
                'loginMessage' => (string) $settings->get(SnsSettingKey::LoginMessage),
            ],
        ];
    }

    /** @return array<string, SnsSettingKey> the pictures this site can change here, by name in the form */
    public static function pictures(): array
    {
        return [...(SurfaceResolver::modernAvailable() ? self::LOGOS : []), 'icon' => SnsSettingKey::BrandFaviconFile];
    }
}
