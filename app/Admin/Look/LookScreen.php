<?php

declare(strict_types=1);

namespace App\Admin\Look;

use App\Admin\AdminApp;
use App\Admin\Items\Gadgets;
use App\Admin\Items\Navigations;
use App\Admin\Screen;
use App\Admin\Settings\Screens\ThemeSettings;
use App\Features\Home\HomeBlocks;
use App\Services\SnsSettingService;
use App\Support\BrandColor;
use App\Support\FaviconFallback;
use App\Support\Feature;
use App\Support\ModernMenu;
use App\Support\OperatorText;
use App\Support\SiteLook;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;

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

    /** Name in the form => setting; `{name}Format` goes with it. */
    public const TEXTS = ['notice' => SnsSettingKey::HomeNotice, 'loginMessage' => SnsSettingKey::LoginMessage];

    protected static int $navigationSort = 2;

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
        return __('Whole site');
    }

    public function note(): ?string
    {
        return match (true) {
            ! SurfaceResolver::modernAvailable() => __('The header logo is set on the Theme page.'),
            SurfaceResolver::classicAvailable() => __('For the Modern screens. The site icon is shown on Classic too, whose colors and logo are set as its theme.'),
            default => null,
        };
    }

    public function links(): array
    {
        return [ThemeSettings::class];
    }

    public function places(): array
    {
        $tabs = SurfaceResolver::modernAvailable() ? [
            'brand' => [SnsSettingKey::SiteLook, SnsSettingKey::BrandColor, SnsSettingKey::BrandLogoFile, SnsSettingKey::BrandLogoWideFile, SnsSettingKey::BrandFaviconFile],
            'menu' => [SnsSettingKey::ModernMenu],
            'home' => [SnsSettingKey::ModernHome, SnsSettingKey::HomeNotice, SnsSettingKey::HomeBlocks],
            'login' => [SnsSettingKey::LoginMessage],
        ] : ['brand' => [SnsSettingKey::BrandColor, SnsSettingKey::BrandFaviconFile]];

        $places = [];
        foreach ($tabs as $tab => $keys) {
            foreach ($keys as $key) {
                $places[] = ['label' => $key->label(), 'url' => self::getUrl().'#'.$tab, 'words' => ''];
            }
        }

        return $places;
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
            'elsewhere' => SurfaceResolver::coexists()
                ? ['note' => __('For the Modern screens. Classic has its own, set as gadgets.'), 'link' => AdminApp::link(Gadgets::class)]
                : null,
            'classicMenu' => SurfaceResolver::coexists()
                ? ['note' => __('For the Modern screens. Classic has menus of its own.'), 'link' => AdminApp::link(Navigations::class)]
                : null,
            'menuRules' => ['always' => ModernMenu::ALWAYS, 'icons' => ModernMenu::ICONS, 'maxBar' => ModernMenu::MAX_BAR, 'maxLinks' => ModernMenu::MAX_LINKS, 'maxLabel' => ModernMenu::MAX_LABEL, 'shipped' => ModernMenu::completed([]), 'features' => Feature::enabledMap()],
            'html' => array_map(static fn (SnsSettingKey $key): array => OperatorText::html($settings, $key), self::TEXTS),
            'lookBrief' => SiteLook::brief(),
            'saved' => [
                'color' => (string) $settings->get(SnsSettingKey::BrandColor),
                'logos' => [...array_map($url, self::LOGOS), 'icon' => $url(SnsSettingKey::BrandFaviconFile)],
                'makeIcon' => $settings->get(SnsSettingKey::BrandFaviconFallback) === FaviconFallback::Generated,
                'home' => $settings->get(SnsSettingKey::ModernHome)->value,
                ...array_map(static fn (SnsSettingKey $key): array => ['text' => (string) $settings->get($key), 'format' => $settings->get($key->formatKey())->value], self::TEXTS),
                'blocks' => HomeBlocks::parse((string) $settings->get(SnsSettingKey::HomeBlocks)),
                'menu' => ModernMenu::parse((string) $settings->get(SnsSettingKey::ModernMenu)),
                'look' => (string) $settings->get(SnsSettingKey::SiteLook),
            ],
        ];
    }

    /** @return array<string, SnsSettingKey> the pictures this site can change here, by name in the form */
    public static function pictures(): array
    {
        return [...(SurfaceResolver::modernAvailable() ? self::LOGOS : []), 'icon' => SnsSettingKey::BrandFaviconFile];
    }
}
