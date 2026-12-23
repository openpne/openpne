<?php

namespace App\Filament\Resources\Gadgets\Pages;

use App\Filament\Resources\Gadgets\Schemas\GadgetForm;
use App\Services\GadgetService;
use App\Support\GadgetConfigRow;
use App\Support\OperatorContentConversion;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * Moves the `config_*` form inputs to/from gadget_configs (the model itself has no config columns),
 * shared by the Create and Edit pages, and clears the gadget cache after a write.
 */
trait PersistsGadgetConfig
{
    /** @var array<string, mixed> */
    private array $gadgetConfig = [];

    /** Whether the gadget's Markdown body was stored when the form was filled; null for a new gadget, and on a page opened before the site was updated to record it. */
    #[Locked]
    public ?bool $markdownStored = null;

    /** Of a page opened before that, a blank or missing body may have been converted since, so it counts as unstored. A body emptied before the update then stays. */
    public function hydratePersistsGadgetConfig(): void
    {
        $this->markdownStored ??= (string) ($this->data[GadgetForm::CONFIG_PREFIX.OperatorContentConversion::GADGET_MARKDOWN] ?? '') !== '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> the config inputs, by config name (prefix stripped)
     */
    private function pullConfig(array $data): array
    {
        $config = [];
        foreach ($data as $key => $value) {
            if (str_starts_with($key, GadgetForm::CONFIG_PREFIX)) {
                $config[substr($key, strlen(GadgetForm::CONFIG_PREFIX))] = $value;
            }
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> $data without its config inputs (so the model save sees only columns)
     */
    private function stripConfig(array $data): array
    {
        return array_filter(
            $data,
            fn (string $key): bool => ! str_starts_with($key, GadgetForm::CONFIG_PREFIX),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function persistConfig(): void
    {
        DB::transaction(function (): void {
            foreach ($this->gadgetConfig as $name => $value) {
                $target = ['gadget_id' => (int) $this->record->getKey(), 'name' => (string) $name];
                $row = ['value' => $value === null ? null : (string) $value];
                $stored = GadgetConfigRow::lockedExists($target['gadget_id'], $target['name']);

                if ($target['name'] === OperatorContentConversion::GADGET_MARKDOWN && ! OperatorContentConversion::savesMarkdown($this->markdownStored ?? false, (string) $value)) {
                    continue;
                }

                $stored
                    ? DB::table('gadget_configs')->where($target)->update($row)
                    : DB::table('gadget_configs')->insert([...$target, ...$row]);
            }
        });

        app(GadgetService::class)->clearCache();
    }
}
