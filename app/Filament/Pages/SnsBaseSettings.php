<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Filament\Support\PanelActor;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * A setting resolves to its install default only while no `sns_settings` row exists.
 *
 * @property-read Schema $form
 */
class SnsBaseSettings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static ?int $navigationSort = 1;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /** The surface_mode row as the switch dialog read it (null = no row); the switch writes only while it still holds. */
    #[Locked]
    public ?string $surfaceModeStored = null;

    /** The effective mode the switch dialog showed, so a config change under an absent or unknown row is caught too. */
    #[Locked]
    public ?string $surfaceModeShown = null;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedIdentification;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Basic SNS settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Basic SNS settings');
    }

    public function getSubheading(): ?string
    {
        return __('The SNS name, title and administrator email address, and the surface mode: whether the site serves the Classic screens, the Modern screens or both.');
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
        return $schema->components([$this->getFormContentComponent(), $this->surfaceModeSection()]);
    }

    /** Apart from the form, so the Basic SNS settings' Save never writes the surface mode. */
    private function surfaceModeSection(): Section
    {
        return Section::make(SnsSettingKey::SurfaceMode->label())
            ->key('surface_mode_section')
            ->description(fn (): string => __($this->storedSurfaceMode()->label()))
            ->schema([
                Text::make(fn (): string => __($this->storedSurfaceMode()->description())),
            ])
            ->footer([$this->changeSurfaceModeAction()]);
    }

    private function changeSurfaceModeAction(): Action
    {
        return Action::make('changeSurfaceMode')
            ->label(__('Change surface mode'))
            ->modalHeading(__('Change surface mode'))
            ->modalSubmitActionLabel(__('Switch'))
            ->mountUsing(function (Schema $schema): void {
                $mode = $this->readSurfaceMode();
                $schema->fill(['surface_mode' => $mode->value]);
            })
            ->schema([
                Text::make(fn (Get $get): string => ($target = $this->chosenSurfaceMode($get('surface_mode'))) === null || $this->isUnchangedChoice($get('surface_mode'))
                    ? __('Current: :mode', ['mode' => __($this->shownSurfaceMode()->label())])
                    : __('Current: :mode → Switch to: :target', ['mode' => __($this->shownSurfaceMode()->label()), 'target' => __($target->label())])),
                Radio::make('surface_mode')
                    ->label(SnsSettingKey::SurfaceMode->label())
                    ->hiddenLabel()
                    ->options(array_combine(
                        array_map(static fn (SurfaceMode $mode): string => $mode->value, self::surfaceModeOrder()),
                        array_map(static fn (SurfaceMode $mode): string => __($mode->label()), self::surfaceModeOrder()),
                    ))
                    ->descriptions(array_combine(
                        array_map(static fn (SurfaceMode $mode): string => $mode->value, self::surfaceModeOrder()),
                        array_map(static fn (SurfaceMode $mode): string => __($mode->description()), self::surfaceModeOrder()),
                    ))
                    ->live()
                    ->required(),
                Group::make([
                    Text::make(__('If you switch:'))->weight('bold'),
                    Text::make(__('This page is loaded again: changes not yet saved in the form above are discarded.')),
                    Group::make(fn (Get $get): array => array_map(
                        static fn (string $note): Text => Text::make(__($note)),
                        $this->chosenSurfaceMode($get('surface_mode'))?->switchNotes($this->shownSurfaceMode()) ?? [],
                    ))->dense(),
                ])->hidden(fn (Get $get): bool => $this->isUnchangedChoice($get('surface_mode'))),
            ])
            ->modalSubmitAction(fn (Action $action): Action => $action->disabled(
                fn (): bool => $this->isUnchangedChoice($this->getMountedAction()?->getRawData()['surface_mode'] ?? null),
            ))
            ->action(function (array $data, Action $action): void {
                $this->switchSurfaceMode($data['surface_mode'] ?? null, $action);
            });
    }

    private function switchSurfaceMode(mixed $choice, Action $action): void
    {
        $mode = $this->chosenSurfaceMode($choice);
        if ($mode === null || $this->surfaceModeShown === null || $mode->value === $this->surfaceModeShown) {
            $action->halt();
        }

        $settings = app(SnsSettingService::class);
        $before = SettingsSnapshot::ofSettings([SnsSettingKey::SurfaceMode]);
        $now = SnsSettingKey::SurfaceMode->decode($settings->stored(SnsSettingKey::SurfaceMode));
        $written = $now->value === $this->surfaceModeShown
            && $settings->putIfUnchanged(SnsSettingKey::SurfaceMode, $this->surfaceModeStored, $mode);

        if (! $written) {
            $this->readSurfaceMode();
            // A halted action renders only its modal, and the section must show the mode just read too.
            $this->forceRender();
            Notification::make()
                ->warning()
                ->title(__('The surface mode was changed elsewhere meanwhile. Check the current mode and choose again.'))
                ->send();
            $action->halt();
        }

        $before->record(self::class, PanelActor::current());

        Notification::make()->success()->title(__('Surface mode switched'))->send();

        // The sidebar shows or hides whole screens by mode, so the page is loaded again.
        $this->redirect(static::getUrl());
    }

    /** Reads the row past every cache tier and remembers what the dialog shows. */
    private function readSurfaceMode(): SurfaceMode
    {
        $this->surfaceModeStored = app(SnsSettingService::class)->stored(SnsSettingKey::SurfaceMode);
        $mode = SnsSettingKey::SurfaceMode->decode($this->surfaceModeStored);
        $this->surfaceModeShown = $mode->value;

        return $mode;
    }

    private function storedSurfaceMode(): SurfaceMode
    {
        return SnsSettingKey::SurfaceMode->decode(app(SnsSettingService::class)->stored(SnsSettingKey::SurfaceMode));
    }

    private function shownSurfaceMode(): SurfaceMode
    {
        return SurfaceMode::tryFrom((string) $this->surfaceModeShown) ?? $this->storedSurfaceMode();
    }

    private function chosenSurfaceMode(mixed $choice): ?SurfaceMode
    {
        return is_string($choice) ? SurfaceMode::tryFrom($choice) : null;
    }

    private function isUnchangedChoice(mixed $choice): bool
    {
        $mode = $this->chosenSurfaceMode($choice);

        return $mode === null || $mode === $this->shownSurfaceMode();
    }

    /** @return list<SurfaceMode> */
    private static function surfaceModeOrder(): array
    {
        return [SurfaceMode::ClassicDefault, SurfaceMode::ModernDefault, SurfaceMode::ModernOnly, SurfaceMode::ClassicOnly];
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
        $before = SettingsSnapshot::ofSettings(SnsSettingKey::inGroup(SettingGroup::Base));

        DB::transaction(function () use ($data): void {
            foreach (SnsSettingKey::inGroup(SettingGroup::Base) as $key) {
                DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($data[$key->value] ?? ''))]], ['key'], ['value']);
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
     * @return array<string, string>
     */
    private function currentValues(): array
    {
        $values = [];
        foreach (SnsSettingKey::inGroup(SettingGroup::Base) as $key) {
            $values[$key->value] = (string) app(SnsSettingService::class)->get($key);
        }

        return $values;
    }

    private function buildSection(): Section
    {
        $fields = [];
        foreach (SnsSettingKey::inGroup(SettingGroup::Base) as $key) {
            $input = TextInput::make($key->value)
                ->label($key->label())
                ->placeholder((string) $key->default())
                ->maxLength($key->maxLength());

            if ($key->isRequired()) {
                $input->required();
            }

            if ($key->isEmail()) {
                $input->email();
            }

            $fields[] = $input;
        }

        return Section::make()
            ->schema($fields);
    }
}
