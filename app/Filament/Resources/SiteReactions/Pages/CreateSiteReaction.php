<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteReactions\Pages;

use App\Filament\Resources\SiteReactions\Concerns\SavesSiteReaction;
use App\Filament\Resources\SiteReactions\SiteReactionResource;
use App\Models\SiteReaction;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateSiteReaction extends CreateRecord
{
    use SavesSiteReaction;

    protected static string $resource = SiteReactionResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->saveReaction(new SiteReaction, $data + ['sort_order' => (int) SiteReaction::max('sort_order') + 10]);
    }
}
