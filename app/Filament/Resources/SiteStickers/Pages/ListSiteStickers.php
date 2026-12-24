<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteStickers\Pages;

use App\Filament\Resources\Pages\ListPage;
use App\Filament\Resources\SiteStickers\SiteStickerResource;
use Filament\Actions\CreateAction;

class ListSiteStickers extends ListPage
{
    protected static string $resource = SiteStickerResource::class;

    public function getSubheading(): string
    {
        return __('Members send these in talks and direct messages, chosen in this order. One that is switched off can no longer be chosen, but stays in the messages already sent.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
