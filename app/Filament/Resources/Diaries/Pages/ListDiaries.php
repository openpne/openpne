<?php

namespace App\Filament\Resources\Diaries\Pages;

use App\Admin\Settings\Screens\DiarySettings;
use App\Filament\Resources\Diaries\DiaryResource;
use App\Filament\Resources\Pages\ListPage;
use App\Filament\Support\ScreenLink;

class ListDiaries extends ListPage
{
    protected static string $resource = DiaryResource::class;

    protected function getHeaderActions(): array
    {
        return [ScreenLink::to(DiarySettings::class)];
    }
}
