<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Admin\Settings\SettingsScreen;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Resources\Resource;

final class ScreenLink
{
    /**
     * @param  class-string<Page>|class-string<\Filament\Resources\Resource>|class-string<SettingsScreen>  $screen
     */
    public static function to(string $screen): Action
    {
        return Action::make('open'.class_basename($screen))
            ->label(fn (): string => $screen::getNavigationLabel())
            ->icon($screen::getNavigationIcon())
            ->color('gray')
            ->url(fn (): string => is_subclass_of($screen, Resource::class) ? $screen::getUrl('index') : $screen::getUrl())
            ->visible(fn (): bool => $screen::canAccess());
    }
}
