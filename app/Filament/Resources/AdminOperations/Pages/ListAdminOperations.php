<?php

namespace App\Filament\Resources\AdminOperations\Pages;

use App\Filament\Resources\AdminOperations\AdminOperationResource;
use App\Filament\Resources\Pages\ListPage;

class ListAdminOperations extends ListPage
{
    protected static string $resource = AdminOperationResource::class;

    public function getSubheading(): ?string
    {
        return __('What administrators did, kept for one year.');
    }
}
