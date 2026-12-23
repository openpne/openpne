<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Filament\Support\PanelActor;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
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
 * Edit the diary policy settings (whether members may make an entry web-public, and the site-wide search's switch and window).
 * `sns_settings` is authoritative; every field is stored verbatim on save and resolves to its
 * OpenPNE 3 default (web-public on) while no row exists.
 *
 * @property-read Schema $form
 */
class DiarySettings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static ?int $navigationSort = 14;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedBookOpen;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('%Diary% settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('%Diary% settings');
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
        $before = SettingsSnapshot::ofSettings(SnsSettingKey::inGroup(SettingGroup::Diary));

        DB::transaction(function () use ($data): void {
            foreach (SnsSettingKey::inGroup(SettingGroup::Diary) as $key) {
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
        foreach (SnsSettingKey::inGroup(SettingGroup::Diary) as $key) {
            $values[$key->value] = app(SnsSettingService::class)->get($key);
        }

        return $values;
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::DiaryAllowWebPublic->value)
                    ->label(SnsSettingKey::DiaryAllowWebPublic->label())
                    // The switch reaches further than its label: OpenPNE 3 made the whole module
                    // members-only while it was off, and OpenPNE 4 keeps that (EnsureWebPublicDiaryEnabled).
                    ->helperText(__('While off, guests cannot open any %diary% page at all.')),
                Toggle::make(SnsSettingKey::DiarySearchEnabled->value)
                    ->label(SnsSettingKey::DiarySearchEnabled->label())
                    ->helperText(__('The site-wide %diary% search. It does not affect the keyword filter inside a member\'s own archive.')),
                Toggle::make(SnsSettingKey::DiarySearchPeriodEnabled->value)
                    ->label(SnsSettingKey::DiarySearchPeriodEnabled->label()),
                TextInput::make(SnsSettingKey::DiarySearchPeriodDays->value)
                    ->label(SnsSettingKey::DiarySearchPeriodDays->label())
                    ->helperText(__('Counted back from today; 0 searches today only. Applies while the limit above is on.'))
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(SnsSettingKey::DIARY_SEARCH_PERIOD_MAX_DAYS)
                    ->required(),
            ]);
    }
}
