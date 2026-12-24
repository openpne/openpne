<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteReactions\Pages;

use App\Filament\Resources\Pages\ListPage;
use App\Filament\Resources\SiteReactions\SiteReactionResource;
use Filament\Actions\CreateAction;

class ListSiteReactions extends ListPage
{
    protected static string $resource = SiteReactionResource::class;

    public function getSubheading(): string
    {
        return __('Members choose from these in this order. One that is switched off can no longer be chosen, but stays where it was given.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
