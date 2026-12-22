<?php

namespace App\Filament\Resources\Gadgets\Pages;

use App\Filament\Resources\Gadgets\GadgetResource;
use App\Filament\Resources\Gadgets\Schemas\GadgetForm;
use App\Services\GadgetService;
use App\Support\OperatorContentConversion;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditGadget extends EditRecord
{
    use PersistsGadgetConfig;

    protected static string $resource = GadgetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->after(fn () => app(GadgetService::class)->clearCache()),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->record->loadMissing('configs');
        $this->markdownStored = $this->record->configs->contains('name', OperatorContentConversion::GADGET_MARKDOWN);
        foreach ($this->record->configs as $config) {
            $data[GadgetForm::CONFIG_PREFIX.$config->name] = $config->value;
        }

        return $data;
    }

    protected function beforeValidate(): void
    {
        // A page opened before the site was updated has no record, but its state has the body only if it had the field.
        if ($this->markdownStored === null && ! array_key_exists(GadgetForm::CONFIG_PREFIX.OperatorContentConversion::GADGET_MARKDOWN, $this->data ?? [])) {
            $this->markdownStored = false;
        }
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->gadgetConfig = $this->pullConfig($data);

        return $this->stripConfig($data);
    }

    protected function afterSave(): void
    {
        $this->persistConfig();
    }
}
