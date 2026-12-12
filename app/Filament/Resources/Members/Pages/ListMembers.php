<?php

namespace App\Filament\Resources\Members\Pages;

use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Tables\MembersTable;
use App\Filament\Resources\Pages\ListPage;

class ListMembers extends ListPage
{
    protected static string $resource = MemberResource::class;

    protected function getHeaderActions(): array
    {
        return [MembersTable::exportAction()];
    }
}
