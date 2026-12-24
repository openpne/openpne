<?php

declare(strict_types=1);

namespace App\Admin;

use App\Admin\Content\ContentScreen;
use App\Admin\Dashboard\Dashboard;
use App\Admin\Files\FileListScreen;
use App\Admin\Groups\GroupListScreen;
use App\Admin\Items\ItemsScreen;
use App\Admin\Look\LookScreen;
use App\Admin\Mail\MailTemplateSettings;
use App\Admin\Members\InviteMembers;
use App\Admin\Members\MemberListScreen;
use App\Admin\Operations\OperationHistoryScreen;
use App\Admin\Settings\FormScreen;
use App\Admin\Settings\Screens;
use App\Admin\System\CacheTools;
use Filament\Events\ServingFilament;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The admin screens served by Inertia (resources/js/admin.tsx), beside the Filament panel that holds the
 * rest. The panel's sidebar is the one list of screens; both kinds draw it.
 */
final class AdminApp
{
    /** @var list<class-string<Screen>> */
    public const SCREENS = [
        Dashboard::class,
        MemberListScreen::class,
        InviteMembers::class,
        ContentScreen::class,
        FileListScreen::class,
        GroupListScreen::class,
        OperationHistoryScreen::class,
        ...self::ITEMS,
        LookScreen::class,
        ...self::SETTINGS,
        MailTemplateSettings::class,
        CacheTools::class,
    ];

    /** @var list<class-string<ItemsScreen>> */
    public const ITEMS = [
        Items\Navigations::class,
        Items\Gadgets::class,
        Items\BannerImages::class,
        Items\Profiles::class,
        Items\GroupCategories::class,
        Items\SiteReactions::class,
        Items\SiteStickers::class,
    ];

    /** @var list<class-string<FormScreen>> */
    public const SETTINGS = [
        Screens\ThemeSettings::class,
        Screens\GadgetLayoutSettings::class,
        Screens\BannerSettings::class,
        Screens\DesignSettings::class,
        Screens\SnsBaseSettings::class,
        Screens\RegistrationSettings::class,
        Screens\MemberPrivacySettings::class,
        Screens\SitePolicySettings::class,
        Screens\TermSettings::class,
        Screens\HtmlInsertionSettings::class,
        Screens\FeatureSettings::class,
        Screens\TimelineSettings::class,
        Screens\DiarySettings::class,
        Screens\GroupSettings::class,
        Screens\StickerSettings::class,
        Screens\ImageSettings::class,
        Screens\LinkCardSettings::class,
        Screens\AiSettings::class,
    ];

    /** @return array<string, class-string<FormScreen>> by the last part of the address */
    public static function settings(): array
    {
        return self::bySlug(self::SETTINGS);
    }

    /** @return array<string, class-string<ItemsScreen>> by the last part of the address */
    public static function items(): array
    {
        return self::bySlug(self::ITEMS);
    }

    /** Whether a request carries settings to store as they are written: to a settings screen or the look editor, or to something under its address. */
    public static function savesSettings(Request $request): bool
    {
        return $request->is('admin/'.LookScreen::slug(), 'admin/'.LookScreen::slug().'/*')
            || $request->isMethod('PUT') && array_any([...self::SETTINGS, MailTemplateSettings::class], static fn (string $screen): bool => $request->is('admin/'.$screen::slug(), 'admin/'.$screen::slug().'/*'));
    }

    /** Whether a URL opens a screen of this app, so that a visit can swap it in. */
    public static function serves(string $url): bool
    {
        $url = (string) strtok($url, '?#');
        $panel = url('/admin');

        return ($url === $panel || str_starts_with($url, $panel.'/')) && self::servesPath(substr($url, strlen($panel)));
    }

    /**
     * Whether a request is this app's to answer: for one of its screens, or for an operation, whose address
     * is under the screen's. By the path alone: behind a proxy the request can read http where links are https.
     */
    public static function answers(Request $request): bool
    {
        return self::servesPath(Str::after('/'.$request->path(), '/admin'))
            || (! $request->isMethod('GET') && array_any(self::SCREENS, static fn (string $screen): bool => $request->is('admin/'.$screen::slug().'/*')));
    }

    /** @return list<NavigationItem> this app's rows of the panel's sidebar */
    public static function navigationItems(): array
    {
        return array_map(static fn (string $screen): NavigationItem => NavigationItem::make($screen)
            ->label($screen::getNavigationLabel(...))
            ->group($screen::getNavigationGroup(...))
            ->sort($screen::getNavigationSort())
            ->icon($screen::getNavigationIcon())
            ->visible($screen::canAccess(...))
            ->url($screen::getUrl(...)), self::SCREENS);
    }

    /**
     * The panel's whole sidebar, a package's rows included.
     *
     * @return list<array{label: string|null, items: list<array<string, mixed>>}>
     */
    public static function navigation(): array
    {
        // As the panel's own middleware does, for the rows registered in bootUsing() and Filament::serving().
        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();
        ServingFilament::dispatch();

        return array_values(array_map(static fn (NavigationGroup $group): array => [
            'label' => self::text($group->getLabel()) ?: null,
            'items' => self::rows($group->getItems()),
        ], Filament::getNavigation()));
    }

    /**
     * @param  class-string  $screen  of this app, or a Filament page
     * @return array{label: string, url: string, inApp: bool}
     */
    public static function link(string $screen): array
    {
        $url = $screen::getUrl();

        return ['label' => $screen::getNavigationLabel(), 'url' => $url, 'inApp' => self::serves($url)];
    }

    /**
     * @param  iterable<NavigationItem>  $items
     * @return list<array<string, mixed>>
     */
    private static function rows(iterable $items): array
    {
        return array_values(collect($items)
            ->filter(static fn (NavigationItem $item): bool => $item->isVisible())
            ->map(static fn (NavigationItem $item): array => [
                'label' => self::text($item->getLabel()),
                'url' => $item->getUrl(),
                'inApp' => self::serves((string) $item->getUrl()),
                'newTab' => $item->shouldOpenUrlInNewTab(),
                'badge' => $item->getBadge(),
                'children' => self::rows($item->getChildItems()),
            ])->all());
    }

    /** @param  string  $path  what follows /admin */
    private static function servesPath(string $path): bool
    {
        return array_any(self::SCREENS, static fn (string $screen): bool => $screen::serves(trim($path, '/')));
    }

    /**
     * @template TScreen of Screen
     *
     * @param  list<class-string<TScreen>>  $screens
     * @return array<string, class-string<TScreen>>
     */
    private static function bySlug(array $screens): array
    {
        return array_combine(array_map(static fn (string $screen): string => $screen::slug(), $screens), $screens);
    }

    private static function text(string|Htmlable|null $label): string
    {
        return $label instanceof Htmlable ? html_entity_decode(strip_tags($label->toHtml())) : (string) $label;
    }
}
