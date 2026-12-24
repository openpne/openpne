<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteStickers\Concerns;

use App\Features\Stickers\Actions\SaveSiteSticker;
use App\Files\FormUpload;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Models\Sticker;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Arr;

trait SavesSiteSticker
{
    /** @param  array<string, mixed>  $data */
    private function saveSticker(Sticker $sticker, array $data): Sticker
    {
        try {
            return app(SaveSiteSticker::class)($sticker, Arr::except($data, ['image']), FormUpload::single($data['image'] ?? null));
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            // The action undid its own writes; the form stays open to retry, instead of a 500.
            Notification::make()->danger()->title($e::userMessage())->send();

            throw new Halt;
        }
    }
}
