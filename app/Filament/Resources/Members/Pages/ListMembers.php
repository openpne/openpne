<?php

namespace App\Filament\Resources\Members\Pages;

use App\Admin\Settings\Screens\RegistrationSettings;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Tables\MembersTable;
use App\Filament\Resources\Pages\ListPage;
use App\Filament\Resources\Profiles\ProfileResource;
use App\Filament\Support\ScreenLink;

class ListMembers extends ListPage
{
    protected static string $resource = MemberResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ScreenLink::to(RegistrationSettings::class),
            ScreenLink::to(ProfileResource::class),
            MembersTable::exportAction(),
        ];
    }
}
