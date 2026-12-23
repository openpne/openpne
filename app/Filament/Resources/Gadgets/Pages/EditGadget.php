<?php

namespace App\Filament\Resources\Gadgets\Pages;

use App\Filament\Resources\Gadgets\GadgetResource;
use App\Filament\Resources\Gadgets\Schemas\GadgetForm;
use App\Filament\Resources\Pages\EditPage;
use App\Gadgets\GadgetKindRegistry;
use App\Services\GadgetService;
use App\Support\OperatorContentConversion;
use Filament\Actions\DeleteAction;

class EditGadget extends EditPage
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

        // What the site draws while no row is stored, as on most gadgets a new site or an OpenPNE 3 one has.
        foreach (GadgetKindRegistry::find($this->record->name)?->configFields($this->record->context) ?? [] as $field) {
            if ($field->default !== null) {
                $data[GadgetForm::CONFIG_PREFIX.$field->name] = (string) $field->default;
            }
        }

        foreach ($this->record->configs->whereNotNull('value') as $config) {
            $data[GadgetForm::CONFIG_PREFIX.$config->name] = $config->value;
        }

        return $data;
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
