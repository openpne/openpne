<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteStickers\Pages;

use App\Filament\Resources\SiteStickers\Concerns\SavesSiteSticker;
use App\Filament\Resources\SiteStickers\SiteStickerResource;
use App\Models\Sticker;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateSiteSticker extends CreateRecord
{
    use SavesSiteSticker;

    protected static string $resource = SiteStickerResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->saveSticker(new Sticker, $data + ['sort_order' => (int) Sticker::query()->whereNull('group_id')->max('sort_order') + 10]);
    }
}
