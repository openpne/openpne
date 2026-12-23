<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;

/**
 * A settings page whose form is one {@see SettingGroup}, each field named by its key: it loads the
 * whole group, writes the whole group and records what changed. A page that keeps some keys back on
 * save, or stores anything besides `sns_settings`, is a page of its own instead of an option here.
 *
 * @property-read Schema $form
 */
abstract class SettingGroupPage extends Page
{
    use HasUnsavedDataChangesAlert;

    /** Attempts at the save's transaction, for a group whose rows another flow locks. */
    protected const int SAVE_ATTEMPTS = 1;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    abstract protected function settingGroup(): SettingGroup;

    /** @return list<Component> */
    abstract protected function formComponents(): array;

    public function mount(): void
    {
        $this->form->fill($this->currentValues());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components($this->formComponents())
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getFormContentComponent()]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')
                        ->label(__('Save'))
                        ->submit('save')
                        ->keyBindings(['mod+s']),
                ]),
            ]);
    }

    public function save(): void
    {
        $keys = SnsSettingKey::inGroup($this->settingGroup());
        // A page opened before the site was updated holds nothing for a key added since, which getState() may read as off.
        $shown = array_filter($keys, fn (SnsSettingKey $key): bool => array_key_exists($key->value, $this->data ?? []));
        $data = $this->form->getState();
        $before = SettingsSnapshot::ofSettings($keys);

        DB::transaction(function () use ($data, $shown): void {
            foreach ($shown as $key) {
                DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($data[$key->value] ?? $key->default()))]], ['key'], ['value']);
            }
        }, attempts: static::SAVE_ATTEMPTS);

        $this->clearCaches();

        $before->record(static::class, PanelActor::current());

        Notification::make()
            ->success()
            ->title(__('Saved'))
            ->send();

        $this->form->fill($this->currentValues());
        $this->rememberData();
    }

    protected function clearCaches(): void
    {
        app(SnsSettingService::class)->clearCache();
    }

    /**
     * @return array<string, mixed>
     */
    protected function currentValues(): array
    {
        $values = [];
        foreach (SnsSettingKey::inGroup($this->settingGroup()) as $key) {
            $values[$key->value] = app(SnsSettingService::class)->get($key);
        }

        return $values;
    }
}
