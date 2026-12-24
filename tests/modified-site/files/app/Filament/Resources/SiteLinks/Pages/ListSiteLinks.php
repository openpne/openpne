<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteLinks\Pages;

use App\Filament\Resources\Pages\ListPage;
use App\Filament\Resources\SiteLinks\SiteLinkResource;
use Filament\Actions\CreateAction;

class ListSiteLinks extends ListPage
{
    protected static string $resource = SiteLinkResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
