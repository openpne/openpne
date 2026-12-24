<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Admin\Settings\Screens\ThemeSettings;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Features\Branding\Actions\SaveBrandingSettings;
use App\Filament\Support\PanelActor;
use App\Filament\Support\ScreenLink;
use App\Files\FormUpload;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\SniffedType;
use App\Files\UploadLimit;
use App\Services\SnsSettingService;
use App\Support\BrandColor;
use App\Support\FaviconFallback;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Locked;

/**
 * The stored file tokens are not existence-checked on render (hot path): deleting the referenced
 * File leaves a dangling URL until a new image is saved here.
 *
 * @property-read Schema $form
 */
class BrandingSettings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static ?int $navigationSort = 8;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * The file settings this page showed an image for. Only these can be cleared: an empty field on a
     * page that showed none says nothing about an image stored since.
     *
     * @var list<string>
     */
    #[Locked]
    public array $filledFiles = [];

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedSwatch;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Logo & color settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Logo & color settings');
    }

    public function mount(): void
    {
        $this->fillFromSettings();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(SnsSettingKey::BrandColor->label())
                    ->schema([
                        ColorPicker::make(SnsSettingKey::BrandColor->value)
                            ->label(SnsSettingKey::BrandColor->label())
                            // Under classic_only the color still paints the generated site icon and the home-screen app.
                            ->helperText(SurfaceResolver::modernAvailable() ? self::surfaceScoped(
                                __('Applies to the Modern member screens, which every phone visitor gets, and the browser chrome. Leave it blank for the built-in color.'),
                                __('Applies to the member screens and the browser chrome. Leave it blank for the built-in color.'),
                            ) : __('Used by the generated site icon and as the color of the home-screen app. Leave it blank for the built-in color.'))
                            // Blank means unbranded; the no-arg factory makes Filament pass the closure
                            // through as a validation rule instead of injecting its arguments.
                            ->rules([
                                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    $hex = is_string($value) ? trim($value) : '';

                                    if ($hex !== '' && ! BrandColor::isValid($hex)) {
                                        $fail(__('Enter a color as a 6-digit hex code, for example #2563eb.'));
                                    }
                                },
                            ]),
                    ]),

                Section::make(__('Logo'))
                    ->description(self::surfaceScoped(
                        __('Shown on the Modern member screens and the login page. Once a logo is chosen, a version for dark screens can be added.').' '.__('The Classic header takes its logo from Appearance (Classic) > Theme.'),
                        __('Shown on the member screens and the login page. Once a logo is chosen, a version for dark screens can be added.'),
                    ))
                    ->headerActions([ScreenLink::to(ThemeSettings::class)])
                    ->hidden(static fn (): bool => ! SurfaceResolver::modernAvailable())
                    ->columns(['md' => 2])
                    ->schema([
                        Group::make([
                            $this->logoField(SnsSettingKey::BrandLogoFile)
                                ->helperText(__('Used where space is narrow, such as the top of a phone. Cropped to a square.')),
                            $this->darkLogoField(SnsSettingKey::BrandLogoDarkFile, SnsSettingKey::BrandLogoFile),
                        ]),
                        Group::make([
                            $this->logoField(SnsSettingKey::BrandLogoWideFile)
                                ->helperText(__('Shown in the menu and on the login page in place of the site name.')),
                            $this->darkLogoField(SnsSettingKey::BrandLogoWideDarkFile, SnsSettingKey::BrandLogoWideFile),
                        ]),
                    ]),

                Section::make(__('Logo'))
                    ->description(__('The header logo is set on the Theme page.'))
                    ->headerActions([ScreenLink::to(ThemeSettings::class)])
                    ->visible(static fn (): bool => ! SurfaceResolver::modernAvailable()),

                Section::make(SnsSettingKey::BrandFaviconFile->label())
                    ->description(self::surfaceScoped(
                        __('Shown in the browser tab on both surfaces and in the admin panel. PNG only, square.'),
                        __('Shown in the browser tab and in the admin panel. PNG only, square.'),
                    ).' '.__('It is the home-screen icon too: upload at least 512×512, or the generated icon is used at the sizes it cannot fill. Transparent areas are filled with white.'))
                    ->schema([
                        $this->imageField(SnsSettingKey::BrandFaviconFile)
                            ->hiddenLabel()
                            // PNG only: App\Http\Controllers\PublicFileController serves .ico / .svg as an
                            // attachment, which a <link rel="icon"> cannot use.
                            ->acceptedFileTypes(SniffedType::withRawNames(['image/png']))
                            ->maxSize(min(1024, UploadLimit::kilobytes()))
                            ->rules(['dimensions:ratio=1,max_width='.UploadLimit::dimension().',max_height='.UploadLimit::dimension()]),
                        Radio::make(SnsSettingKey::BrandFaviconFallback->value)
                            ->label(SnsSettingKey::BrandFaviconFallback->label())
                            ->options([
                                FaviconFallback::Generated->value => __('Generated icon'),
                                FaviconFallback::None->value => __('None'),
                            ])
                            ->descriptions([
                                FaviconFallback::Generated->value => __('The brand color with the first letters of the site name.'),
                                FaviconFallback::None->value => __('The browser shows its own default, as OpenPNE 3 did. The home-screen icon stays the generated one.'),
                            ])
                            ->required(),
                    ]),
            ])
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
        $before = SettingsSnapshot::ofSettings(SnsSettingKey::inGroup(SettingGroup::Branding));
        $brandColor = $data[SnsSettingKey::BrandColor->value] ?? '';

        try {
            app(SaveBrandingSettings::class)(
                is_string($brandColor) ? trim($brandColor) : '',
                $this->fileIntents($data),
                FaviconFallback::tryFrom((string) ($data[SnsSettingKey::BrandFaviconFallback->value] ?? '')),
            );
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            // Not Halt: nothing catches it on a form submit handler, so it surfaces as a 500.
            Notification::make()->danger()->title($e::userMessage())->send();

            return;
        }

        $before->record(self::class, PanelActor::current());

        Notification::make()
            ->success()
            ->title(__('Saved'))
            ->send();

        $this->fillFromSettings();
        $this->rememberData();
    }

    /**
     * Per file setting: the upload that replaces it, null to clear it, or no entry at all to keep the
     * stored file.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, UploadedFile|null>
     */
    private function fileIntents(array $data): array
    {
        $keys = [SnsSettingKey::BrandFaviconFile->value];

        // A hidden section is absent from the data and must not read as emptied.
        if (array_key_exists(SnsSettingKey::BrandLogoFile->value, $data)) {
            $keys = [
                SnsSettingKey::BrandLogoFile->value,
                SnsSettingKey::BrandLogoDarkFile->value,
                SnsSettingKey::BrandLogoWideFile->value,
                SnsSettingKey::BrandLogoWideDarkFile->value,
                ...$keys,
            ];
        }

        $intents = [];

        foreach ($keys as $key) {
            $upload = FormUpload::single($data[$key] ?? null);

            if ($upload !== null) {
                $intents[$key] = $upload;
            } elseif (blank($data[$key] ?? null) && in_array($key, $this->filledFiles, true)) {
                $intents[$key] = null;
            }
        }

        return $intents;
    }

    private function fillFromSettings(): void
    {
        $settings = app(SnsSettingService::class);
        $files = [];

        foreach ([
            SnsSettingKey::BrandLogoFile,
            SnsSettingKey::BrandLogoDarkFile,
            SnsSettingKey::BrandLogoWideFile,
            SnsSettingKey::BrandLogoWideDarkFile,
            SnsSettingKey::BrandFaviconFile,
        ] as $key) {
            $files[$key->value] = (string) $settings->get($key);
        }

        $this->filledFiles = array_keys(array_filter($files, filled(...)));

        $this->form->fill([
            SnsSettingKey::BrandColor->value => (string) $settings->get(SnsSettingKey::BrandColor),
            SnsSettingKey::BrandFaviconFallback->value => $settings->get(SnsSettingKey::BrandFaviconFallback)->value,
            ...$files,
        ]);
    }

    private function logoField(SnsSettingKey $key, string $ground = 'light'): FileUpload
    {
        return $this->imageField($key, $ground)
            ->acceptedFileTypes(SniffedType::withRawNames(['image/jpeg', 'image/png', 'image/gif', 'image/webp']))
            ->maxSize(UploadLimit::kilobytes())
            ->rules(['dimensions:max_width='.UploadLimit::dimension().',max_height='.UploadLimit::dimension()])
            ->live()
            // Filament's remove button skips the re-render that hides the dark version.
            ->afterStateUpdated(fn () => $this->forceRender());
    }

    private function darkLogoField(SnsSettingKey $key, SnsSettingKey $counterpart): FileUpload
    {
        return $this->logoField($key, ground: 'dark')
            ->visible(static fn (Get $get): bool => filled($get($counterpart->value)));
    }

    /** Holds the stored file's token, so the field shows the current image and its own remove button clears it. */
    private function imageField(SnsSettingKey $key, string $ground = 'light'): FileUpload
    {
        return FileUpload::make($key->value)
            ->label($key->label())
            ->image()
            ->imagePreviewHeight('96')
            ->extraAttributes(['data-preview-ground' => $ground])
            // FilePond leaves the field invalid after a refused file is dismissed, and the browser then
            // stops every save without a word.
            ->extraAlpineAttributes(['x-init' => "\$el.addEventListener('FilePond:removefile', () => \$el.querySelector('.filepond--browser')?.setCustomValidity(''))"])
            ->storeFiles(false)
            // The state is a files.name token, not a path on a disk.
            ->fetchFileInformation(false)
            ->getUploadedFileUsing(static fn (string $file): array => [
                'name' => $file,
                'size' => 0,
                'type' => null,
                'url' => route('file.public', ['file' => $file]),
            ]);
    }

    /**
     * Surface-scope wording. With both surfaces served the copy must label which one a setting
     * affects (docs/internals/classic-compatibility.md); on a single-surface install the operator
     * never sees the other, so the copy must not mention surfaces at all.
     */
    private static function surfaceScoped(string $withBoth, string $single): string
    {
        return SurfaceResolver::coexists() ? $withBoth : $single;
    }
}
