<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteReactions\Concerns;

use App\Features\Reactions\Actions\SaveSiteReaction;
use App\Files\FormUpload;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Models\SiteReaction;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Arr;

trait SavesSiteReaction
{
    /** @param  array<string, mixed>  $data */
    private function saveReaction(SiteReaction $reaction, array $data): SiteReaction
    {
        try {
            return app(SaveSiteReaction::class)($reaction, Arr::except($data, ['image']), FormUpload::single($data['image'] ?? null));
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            // The action undid its own writes; the form stays open to retry, instead of a 500.
            Notification::make()->danger()->title($e::userMessage())->send();

            throw new Halt;
        }
    }
}
