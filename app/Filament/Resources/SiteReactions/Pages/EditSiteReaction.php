<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteReactions\Pages;

use App\Filament\Resources\Pages\EditPage;
use App\Filament\Resources\SiteReactions\Concerns\SavesSiteReaction;
use App\Filament\Resources\SiteReactions\SiteReactionResource;
use App\Filament\Resources\SiteReactions\Tables\SiteReactionsTable;
use App\Models\SiteReaction;
use Illuminate\Database\Eloquent\Model;

class EditSiteReaction extends EditPage
{
    use SavesSiteReaction;

    protected static string $resource = SiteReactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SiteReactionsTable::deleteAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var SiteReaction $record */
        return $this->saveReaction($record, $data);
    }
}
