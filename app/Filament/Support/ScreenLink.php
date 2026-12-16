<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Resources\Resource;

final class ScreenLink
{
    /**
     * A link to another admin screen under its sidebar name and icon, shown only while that screen opens.
     *
     * @param  class-string<Page>|class-string<\Filament\Resources\Resource>  $screen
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
