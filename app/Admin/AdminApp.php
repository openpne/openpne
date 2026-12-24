<?php

declare(strict_types=1);

namespace App\Admin;

use App\Admin\Members\MemberListScreen;
use App\Admin\Settings\Screens;
use App\Admin\Settings\SettingsScreen;
use Filament\Events\ServingFilament;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\Request;

/**
 * The admin screens served by Inertia (resources/js/admin.tsx), beside the Filament panel that holds the
 * rest. The panel's sidebar is the one list of screens; both kinds draw it.
 */
final class AdminApp
{
    /** @var list<class-string<Screen>> */
    public const SCREENS = [
        MemberListScreen::class,
        ...self::SETTINGS,
    ];

    /** @var list<class-string<SettingsScreen>> */
    public const SETTINGS = [
        Screens\RegistrationSettings::class,
        Screens\MemberPrivacySettings::class,
        Screens\TimelineSettings::class,
        Screens\DiarySettings::class,
        Screens\ImageSettings::class,
        Screens\LinkCardSettings::class,
        Screens\AiSettings::class,
    ];

    /** @return array<string, class-string<SettingsScreen>> by the last part of the address */
    public static function settings(): array
    {
        return array_combine(array_map(static fn (string $screen): string => $screen::slug(), self::SETTINGS), self::SETTINGS);
    }

    /** Whether a URL opens a screen of this app, so that a visit can swap it in. */
    public static function serves(string $url): bool
    {
        return in_array(strtok($url, '?#'), array_map(static fn (string $screen): string => $screen::getUrl(), self::SCREENS), true);
    }

    /** Whether a request is this app's to answer: for one of its screens, or for an operation, whose address is under the screen's. */
    public static function answers(Request $request): bool
    {
        foreach (self::SCREENS as $screen) {
            if ($request->is('admin/'.$screen::slug()) || (! $request->isMethod('GET') && $request->is('admin/'.$screen::slug().'/*'))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<NavigationItem> this app's rows of the panel's sidebar */
    public static function navigationItems(): array
    {
        return array_map(static fn (string $screen): NavigationItem => NavigationItem::make($screen)
            ->label($screen::getNavigationLabel(...))
            ->group($screen::getNavigationGroup(...))
            ->sort($screen::getNavigationSort())
            ->icon($screen::getNavigationIcon())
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
        return ['label' => $screen::getNavigationLabel(), 'url' => $screen::getUrl(), 'inApp' => self::serves($screen::getUrl())];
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

    private static function text(string|Htmlable|null $label): string
    {
        return $label instanceof Htmlable ? html_entity_decode(strip_tags($label->toHtml())) : (string) $label;
    }
}
