<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteStickers\Pages;

use App\Filament\Resources\Pages\EditPage;
use App\Filament\Resources\SiteStickers\Concerns\SavesSiteSticker;
use App\Filament\Resources\SiteStickers\SiteStickerResource;
use App\Filament\Resources\SiteStickers\Tables\SiteStickersTable;
use App\Models\Sticker;
use Illuminate\Database\Eloquent\Model;

class EditSiteSticker extends EditPage
{
    use SavesSiteSticker;

    protected static string $resource = SiteStickerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SiteStickersTable::deleteAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Sticker $record */
        return $this->saveSticker($record, $data);
    }
}
