<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Features\Branding\Actions\SaveBrandingSettings;
use App\Filament\Concerns\HiddenWhenModernOnly;
use App\Filament\Concerns\PhoneSurfaceSubheading;
use App\Filament\Support\PanelActor;
use App\Files\FormUpload;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\SniffedType;
use App\Files\UploadLimit;
use App\Services\SnsSettingService;
use App\Support\ClassicTheme;
use App\Support\ClassicThemes;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

/**
 * @property-read Schema $form
 */
class ThemeSettings extends Page
{
    use HasUnsavedDataChangesAlert;
    use HiddenWhenModernOnly;
    use PhoneSurfaceSubheading;

    protected static ?int $navigationSort = 0;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedSwatch;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Appearance (Classic)');
    }

    public static function getNavigationLabel(): string
    {
        return __('Theme');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Theme');
    }

    public function mount(): void
    {
        $this->form->fill($this->currentValues());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([$this->buildSection(), $this->logoSection()])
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
        $before = SettingsSnapshot::ofSettings([SnsSettingKey::ClassicTheme, SnsSettingKey::ClassicLogoFile]);
        $key = SnsSettingKey::ClassicTheme;

        // The logo first: a refused picture halts the save before the theme changes under it.
        $logo = FormUpload::single($data[SnsSettingKey::ClassicLogoFile->value] ?? null);
        $files = match (true) {
            $logo !== null => [SnsSettingKey::ClassicLogoFile->value => $logo],
            (bool) ($data['remove_classic_logo'] ?? false) => [SnsSettingKey::ClassicLogoFile->value => null],
            default => [],
        };

        if ($files !== []) {
            try {
                app(SaveBrandingSettings::class)(null, $files);
            } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
                Notification::make()->danger()->title($e::userMessage())->send();

                return;
            }
        }

        DB::table('sns_settings')->upsert(
            [['key' => $key->value, 'value' => $key->encode($key->coerce($data[$key->value] ?? ''))]],
            ['key'],
            ['value'],
        );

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
        return [
            SnsSettingKey::ClassicTheme->value => (string) app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme),
            'remove_classic_logo' => false,
        ];
    }

    private function buildSection(): Section
    {
        $themes = ClassicThemes::all();
        $options = ['' => __('OpenPNE 3 default skin')] + array_map(static fn (ClassicTheme $theme): string => $theme->name, $themes);

        return Section::make()
            ->schema([
                Radio::make(SnsSettingKey::ClassicTheme->value)
                    ->label(SnsSettingKey::ClassicTheme->label())
                    ->options($options)
                    ->in(array_keys($options))
                    ->descriptions(array_map(
                        static fn (ClassicTheme $theme): string => implode(' — ', array_filter([$theme->description, $theme->author], static fn (string $part): bool => $part !== '')),
                        $themes,
                    ))
                    ->helperText(__('The cerulean themes load a font from Google Fonts in every visitor\'s browser.'))
                    ->live(),
            ]);
    }

    /** The preview reads the unsaved theme choice and the stored logo, at render: the request that saves has already built this schema. */
    private function logoSection(): Section
    {
        $key = SnsSettingKey::ClassicLogoFile;

        return Section::make($key->label())
            ->description(__('Shown in the header of the member screens. The default skin fits it into its 100×80 logo slot; a theme shows it beside the site name, cropped to a square.'))
            ->schema([
                View::make('filament.pages.classic-logo-preview')
                    ->viewData(static fn (Get $get): array => [
                        'theme' => ClassicThemes::find((string) $get(SnsSettingKey::ClassicTheme->value)),
                        'logoUrl' => classic_logo_url(),
                        'customCssUrl' => classic_custom_css_url(),
                        'snsName' => sns_name(),
                    ]),

                FileUpload::make($key->value)
                    ->label(__('Upload a new logo'))
                    ->image()
                    ->acceptedFileTypes(SniffedType::withRawNames(['image/jpeg', 'image/png', 'image/gif', 'image/webp']))
                    ->maxSize(UploadLimit::kilobytes())
                    ->rules(['dimensions:max_width='.UploadLimit::dimension().',max_height='.UploadLimit::dimension()])
                    ->storeFiles(false)
                    ->helperText(static fn (): ?string => classic_logo_url() === null ? null : __('Upload a new image to replace the current one.')),

                Toggle::make('remove_classic_logo')
                    ->label(__('Remove the current logo'))
                    ->visible(static fn (): bool => classic_logo_url() !== null),
            ]);
    }
}
