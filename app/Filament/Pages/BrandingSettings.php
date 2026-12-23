<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\Branding\Actions\SaveBrandingSettings;
use App\Filament\Support\ScreenLink;
use App\Files\FormUpload;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\SniffedType;
use App\Files\UploadLimit;
use App\Services\SnsSettingService;
use App\Support\BrandColor;
use App\Support\FaviconFallback;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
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
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\UploadedFile;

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
        $this->form->fill($this->currentValues());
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

                $this->fileSection(
                    SnsSettingKey::BrandLogoFile,
                    brand_logo_url(...),
                    self::surfaceScoped(
                        __('Shown as the brand mark in the Modern member screens, which every phone visitor gets. A square image is recommended: it renders in a square slot and is cropped to fill. The Classic header takes its logo from Appearance (Classic) > Theme.'),
                        __('Shown as the brand mark in the member screens. A square image is recommended: it renders in a square slot and is cropped to fill.'),
                    ),
                    FileUpload::make(SnsSettingKey::BrandLogoFile->value)
                        ->label(__('Upload a new logo'))
                        ->image()
                        ->acceptedFileTypes(SniffedType::withRawNames(['image/jpeg', 'image/png', 'image/gif', 'image/webp']))
                        ->maxSize(UploadLimit::kilobytes())
                        ->rules(['dimensions:max_width='.self::maxDimension().',max_height='.self::maxDimension()])
                        ->storeFiles(false),
                    'remove_brand_logo',
                    __('Remove the current logo'),
                )
                    ->headerActions([ScreenLink::to(ThemeSettings::class)])
                    ->hidden(static fn (): bool => ! SurfaceResolver::modernAvailable()),

                Section::make(SnsSettingKey::BrandLogoFile->label())
                    ->description(__('The header logo is set on the Theme page.'))
                    ->headerActions([ScreenLink::to(ThemeSettings::class)])
                    ->visible(static fn (): bool => ! SurfaceResolver::modernAvailable()),

                $this->fileSection(
                    SnsSettingKey::BrandFaviconFile,
                    brand_favicon_url(...),
                    self::surfaceScoped(
                        __('Shown in the browser tab on both surfaces and in the admin panel. PNG only, square.'),
                        __('Shown in the browser tab and in the admin panel. PNG only, square.'),
                    ).' '.__('It is the home-screen icon too: upload at least 512×512, or the generated icon is used at the sizes it cannot fill. Transparent areas are filled with white.'),
                    FileUpload::make(SnsSettingKey::BrandFaviconFile->value)
                        ->label(__('Upload a new favicon'))
                        ->image()
                        // PNG only: App\Http\Controllers\PublicFileController serves .ico / .svg as an
                        // attachment, which a <link rel="icon"> cannot use.
                        ->acceptedFileTypes(SniffedType::withRawNames(['image/png']))
                        ->maxSize(min(1024, UploadLimit::kilobytes()))
                        ->rules(['dimensions:ratio=1,max_width='.self::maxDimension().',max_height='.self::maxDimension()])
                        ->storeFiles(false),
                    'remove_brand_favicon',
                    __('Remove the current favicon'),
                    [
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
                    ],
                ),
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

        Notification::make()
            ->success()
            ->title(__('Saved'))
            ->send();

        $this->form->fill($this->currentValues());
        $this->rememberData();
    }

    /**
     * Per file setting: the upload that replaces it, null to clear it, or no entry at all to keep the
     * stored file — the upload field is empty on a plain save, which must not wipe the current image.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, UploadedFile|null>
     */
    private function fileIntents(array $data): array
    {
        $intents = [];

        foreach ([
            SnsSettingKey::BrandLogoFile->value => 'remove_brand_logo',
            SnsSettingKey::BrandFaviconFile->value => 'remove_brand_favicon',
        ] as $key => $removeField) {
            $upload = FormUpload::single($data[$key] ?? null);

            if ($upload !== null) {
                $intents[$key] = $upload;
            } elseif ($data[$removeField] ?? false) {
                $intents[$key] = null;
            }
        }

        return $intents;
    }

    /**
     * The upload fields are deliberately absent: they never reload the stored bytes, and a filled
     * field would read as "this is what will be saved" when leaving it blank is what keeps the file.
     *
     * @return array<string, mixed>
     */
    private function currentValues(): array
    {
        return [
            SnsSettingKey::BrandColor->value => (string) app(SnsSettingService::class)->get(SnsSettingKey::BrandColor),
            SnsSettingKey::BrandFaviconFallback->value => app(SnsSettingService::class)->get(SnsSettingKey::BrandFaviconFallback)->value,
            'remove_brand_logo' => false,
            'remove_brand_favicon' => false,
        ];
    }

    /**
     * $currentUrl is resolved at render, not at build: the request that saves has already built this
     * schema, and the preview must show what was just stored.
     *
     * @param  Closure(): ?string  $currentUrl
     * @param  list<Component>  $after  fields that follow the upload controls
     */
    private function fileSection(SnsSettingKey $key, Closure $currentUrl, string $description, FileUpload $upload, string $removeField, string $removeLabel, array $after = []): Section
    {
        return Section::make($key->label())
            ->description($description)
            ->schema([
                Image::make(fn (): string => $currentUrl() ?? '', $key->label())
                    ->imageHeight('96px')
                    ->visible(fn (): bool => $currentUrl() !== null),

                $upload->helperText(fn (): ?string => $currentUrl() === null ? null : __('Upload a new image to replace the current one.')),

                Toggle::make($removeField)
                    ->label($removeLabel)
                    ->visible(fn (): bool => $currentUrl() !== null),

                ...$after,
            ]);
    }

    private static function maxDimension(): int
    {
        return UploadLimit::dimension();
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
