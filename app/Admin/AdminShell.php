<?php

declare(strict_types=1);

namespace App\Admin;

use App\Filament\Pages\DiarySettings;
use App\Filament\Pages\RegistrationSettings;
use App\Filament\Resources\Members\MemberResource;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;

/**
 * The sidebar while the panel is part Filament, part Inertia: read from Filament, with the screens that
 * have moved pointed at their new address, so a package's screens and the hidden ones follow the panel.
 */
final class AdminShell
{
    /** @return array<string, string> new address by the Filament one */
    private static function moved(): array
    {
        return [
            MemberResource::getUrl('index') => route('admin.next.members'),
            DiarySettings::getUrl() => route('admin.next.settings', 'diary'),
            RegistrationSettings::getUrl() => route('admin.next.settings', 'registration'),
        ];
    }

    /** @return list<array{label: string|null, items: list<array{label: string, url: string, moved: bool}>}> */
    public static function navigation(): array
    {
        Filament::setCurrentPanel('admin');
        $moved = self::moved();

        return array_values(array_map(static fn (NavigationGroup $group): array => [
            'label' => $group->getLabel() ?: null,
            'items' => array_values(array_map(static fn (NavigationItem $item): array => [
                'label' => $item->getLabel(),
                'url' => $moved[$item->getUrl()] ?? (string) $item->getUrl(),
                'moved' => isset($moved[$item->getUrl()]),
            ], collect($group->getItems())->all())),
        ], Filament::getNavigation()));
    }
}
