<?php

namespace App\Filament\Resources\GroupCategories\Pages;

use App\Filament\Resources\GroupCategories\GroupCategoryResource;
use App\Filament\Resources\Pages\EditPage;
use Filament\Actions\DeleteAction;

class EditGroupCategory extends EditPage
{
    protected static string $resource = GroupCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
