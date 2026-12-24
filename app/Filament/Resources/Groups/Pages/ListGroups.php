<?php

namespace App\Filament\Resources\Groups\Pages;

use App\Admin\Items\GroupCategories;
use App\Admin\Settings\Screens\GroupSettings;
use App\Filament\Resources\Groups\GroupResource;
use App\Filament\Resources\Pages\ListPage;
use App\Filament\Support\ScreenLink;

class ListGroups extends ListPage
{
    protected static string $resource = GroupResource::class;

    protected function getHeaderActions(): array
    {
        return [ScreenLink::to(GroupSettings::class), ScreenLink::to(GroupCategories::class)];
    }
}
