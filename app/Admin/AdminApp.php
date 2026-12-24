<?php

declare(strict_types=1);

namespace App\Admin;

use App\Admin\Settings\Screens;
use App\Admin\Settings\SettingsScreen;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;

/**
 * The admin screens served by Inertia (resources/js/admin.tsx), beside the Filament panel that holds the
 * rest. The panel's sidebar is the one list of screens; both kinds draw it.
 */
final class AdminApp
{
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
        return in_array(strtok($url, '?#'), array_map(static fn (string $screen): string => $screen::getUrl(), self::SETTINGS), true);
    }

    /** @return list<NavigationItem> this app's rows of the panel's sidebar */
    public static function navigationItems(): array
    {
        return array_map(static fn (string $screen): NavigationItem => NavigationItem::make($screen)
            ->label($screen::getNavigationLabel(...))
            ->group($screen::getNavigationGroup(...))
            ->sort($screen::getNavigationSort())
            ->icon($screen::getNavigationIcon())
            ->url($screen::getUrl(...)), self::SETTINGS);
    }

    /** @return list<array{label: string|null, items: list<array{label: string, url: string, inApp: bool}>}> */
    public static function navigation(): array
    {
        Filament::setCurrentPanel('admin');

        return array_values(array_map(static fn (NavigationGroup $group): array => [
            'label' => $group->getLabel() ?: null,
            'items' => array_values(array_map(
                static fn (NavigationItem $item): array => self::row($item->getLabel(), (string) $item->getUrl()),
                collect($group->getItems())->all(),
            )),
        ], Filament::getNavigation()));
    }

    /**
     * @param  class-string  $screen  of this app, or a Filament page
     * @return array{label: string, url: string, inApp: bool}
     */
    public static function link(string $screen): array
    {
        return self::row($screen::getNavigationLabel(), $screen::getUrl());
    }

    /** @return array{label: string, url: string, inApp: bool} */
    private static function row(string $label, string $url): array
    {
        return ['label' => $label, 'url' => $url, 'inApp' => self::serves($url)];
    }
}
