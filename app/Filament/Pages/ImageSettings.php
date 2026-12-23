<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Filament\Support\PanelActor;
use App\Files\ImageUploadPolicy;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

/**
 * @property-read Schema $form
 */
class ImageSettings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static ?int $navigationSort = 17;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedPhoto;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Image upload settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Image upload settings');
    }

    public function mount(): void
    {
        $this->form->fill($this->currentValues());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([$this->buildSection()])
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
        $data = $this->form->getState();
        $before = SettingsSnapshot::ofSettings(SnsSettingKey::inGroup(SettingGroup::Images));

        DB::transaction(function () use ($data): void {
            foreach (SnsSettingKey::inGroup(SettingGroup::Images) as $key) {
                DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($data[$key->value] ?? $key->default()))]], ['key'], ['value']);
            }
        });

        app(SnsSettingService::class)->clearCache();

        $before->record(self::class, PanelActor::current());

        Notification::make()
            ->success()
            ->title(__('Saved'))
            ->send();

        $this->form->fill($this->currentValues());
        $this->rememberData();
    }

    /**
     * @return array<string, mixed>
     */
    private function currentValues(): array
    {
        $values = [];
        foreach (SnsSettingKey::inGroup(SettingGroup::Images) as $key) {
            $values[$key->value] = app(SnsSettingService::class)->get($key);
        }

        return $values;
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::ImageUploadBrowserShrink->value)
                    ->label(SnsSettingKey::ImageUploadBrowserShrink->label())
                    ->helperText(__('A large picture (over :px px on a side, or over :kb KB) is shrunk on the member\'s device before it is sent, and its location data does not survive that. Off, the original file is sent and anything over the upload limit is refused, except a picture whose area the member chooses in a Modern picker (a profile image, %community% picture or header image).', [
                        'px' => number_format(ImageUploadPolicy::maxEdge()),
                        'kb' => number_format(intdiv(ImageUploadPolicy::passthroughBytes(), 1024)),
                    ])),
            ]);
    }
}
