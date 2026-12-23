<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\BrandingSettings;
use App\Files\FileStorage;
use App\Files\FileUploader;
use App\Files\GeneratedIcon;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessor;
use App\Files\ImageProcessorUnavailableException;
use App\Files\ImageTooLargeException;
use App\Models\File;
use App\Services\SnsSettingService;
use App\Support\FaviconFallback;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BrandingSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Start from a clean settings table: the base TestCase seeds the Auth-group baseline, which
        // this page must never touch.
        DB::table('sns_settings')->truncate();
        app(SnsSettingService::class)->clearCache();

        // The refusals asserted here are GD's: the sidecar takes an animated WebP.
        config()->set('openpne.images.processor', 'gd');
        $this->app->forgetInstance(ImageProcessor::class);

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_saving_stores_the_brand_color_verbatim(): void
    {
        Livewire::test(BrandingSettings::class)
            ->fillForm(['brand_color' => '#0088AA'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('data.brand_color', '#0088AA');

        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_color', 'value' => '#0088AA']);
    }

    public function test_a_blank_color_is_stored_as_unbranded(): void
    {
        Livewire::test(BrandingSettings::class)
            ->fillForm(['brand_color' => ''])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_color', 'value' => '']);
        $this->assertNull(brand_color());
    }

    public function test_a_malformed_color_is_rejected(): void
    {
        Livewire::test(BrandingSettings::class)
            ->fillForm(['brand_color' => 'cornflower'])
            ->call('save')
            ->assertHasErrors('data.brand_color');

        $this->assertDatabaseMissing('sns_settings', ['key' => 'brand_color']);
    }

    public function test_a_save_without_a_new_image_writes_only_the_brand_color(): void
    {
        Livewire::test(BrandingSettings::class)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_color', 'value' => '']);
        // The fallback is written only when it changes: the form sent its default.
        $this->assertSame(1, DB::table('sns_settings')->count());
    }

    public function test_choosing_no_icon_is_stored_and_read_back(): void
    {
        Livewire::test(BrandingSettings::class)
            ->set('data.brand_favicon_fallback', 'none')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_favicon_fallback', 'value' => 'none']);
        $this->assertSame('none', Livewire::test(BrandingSettings::class)->get('data')['brand_favicon_fallback']);
    }

    public function test_the_admin_panel_favicon_follows_the_site_icon(): void
    {
        $this->assertSame(route('favicon.svg', ['v' => app(GeneratedIcon::class)->version()]), Filament::getCurrentPanel()->getFavicon());

        $this->setSnsSetting(SnsSettingKey::BrandFaviconFallback, FaviconFallback::None);
        $this->assertNull(Filament::getCurrentPanel()->getFavicon());

        $file = app(FileUploader::class)->store(
            UploadedFile::fake()->image('icon.png', 32, 32),
            explicitVisibility: File::VISIBILITY_PUBLIC,
        );
        $this->setSnsSetting(SnsSettingKey::BrandFaviconFile, $file->name);

        $this->assertSame(route('file.public', ['file' => $file->name]), Filament::getCurrentPanel()->getFavicon());
    }

    public function test_the_page_exposes_only_its_own_state(): void
    {
        // Drift guard: the page holds part of the Branding group, not all of it, so this list is spelled out rather than derived from the Branding group.
        $actual = array_keys(Livewire::test(BrandingSettings::class)->get('data'));
        sort($actual);

        $expected = [
            SnsSettingKey::BrandColor->value,
            SnsSettingKey::BrandFaviconFallback->value,
            SnsSettingKey::BrandFaviconFile->value,
            SnsSettingKey::BrandLogoFile->value,
            SnsSettingKey::BrandLogoDarkFile->value,
            SnsSettingKey::BrandLogoWideFile->value,
            SnsSettingKey::BrandLogoWideDarkFile->value,
        ];
        sort($expected);

        $this->assertSame($expected, $actual);
    }

    public function test_the_copy_labels_the_surface_scope_while_classic_is_available(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault);

        Livewire::test(BrandingSettings::class)
            ->assertSee('モダンの会員画面')
            ->assertSee('クラシックのヘッダーのロゴは「デザイン（クラシック）」＞「テーマ」で設定します')
            ->assertSee('クラシック・モダン両方');
    }

    public function test_the_copy_never_mentions_surfaces_under_modern_only(): void
    {
        // The modern_only invariant: nothing the operator sees may acknowledge Classic exists —
        // including the scope labels this page carries in the mixed modes.
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernOnly);

        Livewire::test(BrandingSettings::class)
            ->assertSee('会員画面')
            ->assertDontSee('クラシック')
            ->assertDontSee('モダン');
    }

    public function test_under_classic_only_the_logo_is_absent_and_the_color_copy_names_the_icon(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly);

        Livewire::test(BrandingSettings::class)
            ->assertFormFieldHidden(SnsSettingKey::BrandLogoFile->value)
            ->assertSee('自動生成のサイトアイコン')
            ->assertDontSee('クラシック')
            ->assertDontSee('モダン');
    }

    public function test_saving_under_classic_only_keeps_a_stored_logo(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly);
        $this->setSnsSetting(SnsSettingKey::BrandLogoFile, 'kept-logo-token');

        // The hidden field emptied anyway: a hidden section's state must not reach the save.
        Livewire::test(BrandingSettings::class)
            ->fillForm([SnsSettingKey::BrandColor->value => '#2563eb', SnsSettingKey::BrandLogoFile->value => []])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoFile->value, 'value' => 'kept-logo-token']);
    }

    public function test_saving_keeps_the_classic_logo(): void
    {
        $this->storeCurrentImages();
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'classic-logo-token');

        Livewire::test(BrandingSettings::class)
            ->set('data.'.SnsSettingKey::BrandLogoFile->value, [])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::ClassicLogoFile->value, 'value' => 'classic-logo-token']);
    }

    public function test_a_save_that_touches_no_image_keeps_every_one(): void
    {
        [$logo, $favicon] = $this->storeCurrentImages();
        $this->setSnsSetting(SnsSettingKey::BrandLogoDarkFile, 'dark-token');

        Livewire::test(BrandingSettings::class)
            ->fillForm([SnsSettingKey::BrandColor->value => '#2563eb'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoFile->value, 'value' => $logo->name]);
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoDarkFile->value, 'value' => 'dark-token']);
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandFaviconFile->value, 'value' => $favicon->name]);
        $this->assertSame(2, File::count());
    }

    public function test_the_wide_logo_and_its_dark_version_are_stored_in_one_save(): void
    {
        $page = Livewire::test(BrandingSettings::class)
            ->assertFormFieldHidden(SnsSettingKey::BrandLogoWideDarkFile->value)
            ->set('data.'.SnsSettingKey::BrandLogoWideFile->value, UploadedFile::fake()->image('wide.png', 400, 80))
            ->assertFormFieldVisible(SnsSettingKey::BrandLogoWideDarkFile->value)
            ->assertFormFieldHidden(SnsSettingKey::BrandLogoDarkFile->value)
            ->set('data.'.SnsSettingKey::BrandLogoWideDarkFile->value, UploadedFile::fake()->image('wide-dark.png', 400, 80))
            ->call('save')
            ->assertHasNoErrors();

        $logo = brand_logo(SnsSettingKey::BrandLogoWideFile, SnsSettingKey::BrandLogoWideDarkFile);
        $this->assertNotNull($logo['darkUrl'] ?? null);
        $this->assertNotSame($logo['url'], $logo['darkUrl']);

        // The page that saved shows the stored images, so saving it again keeps them.
        $page->call('save')->assertHasNoErrors();
        $this->assertSame($logo, brand_logo(SnsSettingKey::BrandLogoWideFile, SnsSettingKey::BrandLogoWideDarkFile));
    }

    public function test_removing_a_logo_takes_its_dark_version_and_nothing_else(): void
    {
        [$logo, $favicon] = $this->storeCurrentImages();
        $dark = app(FileUploader::class)->store(UploadedFile::fake()->image('dark.png', 32, 32), explicitVisibility: File::VISIBILITY_PUBLIC);
        $this->setSnsSetting(SnsSettingKey::BrandLogoDarkFile, $dark->name);
        $this->setSnsSetting(SnsSettingKey::BrandLogoWideFile, 'wide-token');

        Livewire::test(BrandingSettings::class)
            ->set('data.'.SnsSettingKey::BrandLogoFile->value, [])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoFile->value, 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoDarkFile->value, 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoWideFile->value, 'value' => 'wide-token']);
        $this->assertSame([$favicon->name], File::pluck('name')->all());
    }

    public function test_an_empty_field_does_not_clear_an_image_stored_after_the_page_was_opened(): void
    {
        $page = Livewire::test(BrandingSettings::class);
        [$logo, $favicon] = $this->storeCurrentImages();

        $page->call('save')->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoFile->value, 'value' => $logo->name]);
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandFaviconFile->value, 'value' => $favicon->name]);
    }

    public function test_the_upload_fields_follow_the_configured_cap(): void
    {
        config()->set('openpne.images.max_upload_kilobytes', 123);

        Livewire::test(BrandingSettings::class)
            ->assertFormFieldExists(SnsSettingKey::BrandLogoFile->value, checkFieldUsing: fn (FileUpload $field): bool => $field->getMaxSize() === 123)
            ->assertFormFieldExists(SnsSettingKey::BrandFaviconFile->value, checkFieldUsing: fn (FileUpload $field): bool => $field->getMaxSize() === 123);
    }

    public function test_the_favicon_keeps_its_own_ceiling_under_a_larger_cap(): void
    {
        config()->set('openpne.images.max_upload_kilobytes', 20480);

        Livewire::test(BrandingSettings::class)
            ->assertFormFieldExists(SnsSettingKey::BrandLogoFile->value, checkFieldUsing: fn (FileUpload $field): bool => $field->getMaxSize() === 20480)
            ->assertFormFieldExists(SnsSettingKey::BrandFaviconFile->value, checkFieldUsing: fn (FileUpload $field): bool => $field->getMaxSize() === 1024);
    }

    /**
     * @return array<string, array{0: string, 1: Closure(): UploadedFile}>
     */
    public static function refusedPictures(): array
    {
        return [
            'an animated WebP as the logo' => [SnsSettingKey::BrandLogoFile->value, fn (): UploadedFile => UploadedFile::fake()->createWithContent(
                'logo.webp',
                (string) file_get_contents(base_path('tests/Fixtures/images/webp-animated-3frames.webp')),
            )],
            'a PNG cut off in its image data as the favicon' => [SnsSettingKey::BrandFaviconFile->value, fn (): UploadedFile => UploadedFile::fake()->createWithContent(
                'icon.png',
                substr(self::noisyPng(64), 0, 600),
            )],
            'a PNG whose image data is garbage as the favicon' => [SnsSettingKey::BrandFaviconFile->value, fn (): UploadedFile => UploadedFile::fake()->createWithContent(
                'icon.png',
                self::pngWithGarbageData(64),
            )],
        ];
    }

    /** @param  Closure(): UploadedFile  $upload */
    #[DataProvider('refusedPictures')]
    public function test_a_refused_picture_is_reported_and_nothing_is_saved(string $field, Closure $upload): void
    {
        [$logo, $favicon] = $this->storeCurrentImages();
        $this->setSnsSetting(SnsSettingKey::BrandColor, '#111111');
        $files = File::count();

        $page = Livewire::test(BrandingSettings::class)
            ->fillForm([SnsSettingKey::BrandColor->value => '#2563eb'])
            ->set('data.'.$field, [])
            ->set('data.'.$field, $upload())
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified(Notification::make()->danger()->title(ImageProcessingException::userMessage()));

        $this->assertSame('#2563eb', $page->get('data')[SnsSettingKey::BrandColor->value]);
        $this->assertSame($files, File::count());
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandColor->value, 'value' => '#111111']);
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoFile->value, 'value' => $logo->name]);
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandFaviconFile->value, 'value' => $favicon->name]);
    }

    public function test_a_picture_over_the_source_pixel_limit_is_reported_as_too_large(): void
    {
        config()->set('openpne.images.max_source_pixels', 100);

        Livewire::test(BrandingSettings::class)
            ->set('data.'.SnsSettingKey::BrandFaviconFile->value, UploadedFile::fake()->image('icon.png', 64, 64))
            ->call('save')
            ->assertNotified(Notification::make()->danger()->title(ImageTooLargeException::userMessage()));

        $this->assertDatabaseMissing('sns_settings', ['key' => SnsSettingKey::BrandFaviconFile->value]);
    }

    public function test_a_refused_favicon_takes_back_the_logo_stored_before_it(): void
    {
        [$logo, $favicon] = $this->storeCurrentImages();
        $files = File::count();
        // Under GD a picture costs 1024 pixels per row up to 1024 wide: the logo is 8 rows, the favicon 64.
        config()->set('openpne.images.max_source_pixels', 10_000);

        $page = Livewire::test(BrandingSettings::class)
            ->fillForm([SnsSettingKey::BrandColor->value => '#2563eb'])
            ->set('data.'.SnsSettingKey::BrandLogoFile->value, [])
            ->set('data.'.SnsSettingKey::BrandLogoFile->value, UploadedFile::fake()->image('logo.png', 32, 8))
            ->set('data.'.SnsSettingKey::BrandFaviconFile->value, [])
            ->set('data.'.SnsSettingKey::BrandFaviconFile->value, UploadedFile::fake()->image('icon.png', 64, 64))
            ->call('save')
            ->assertNotified(Notification::make()->danger()->title(ImageTooLargeException::userMessage()));

        $this->assertSame('#2563eb', $page->get('data')[SnsSettingKey::BrandColor->value]);
        $this->assertSame($files, File::count());
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoFile->value, 'value' => $logo->name]);
        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandFaviconFile->value, 'value' => $favicon->name]);
        $this->assertTrue(app(FileStorage::class)->exists($logo));
        $this->assertTrue(app(FileStorage::class)->exists($favicon));
    }

    public function test_an_unreachable_imgproxy_is_reported_as_unavailable(): void
    {
        config()->set('openpne.images.processor', 'imgproxy');
        config()->set('openpne.images.imgproxy', [...config('openpne.images.imgproxy'), 'url' => 'http://127.0.0.1:1', 'key' => str_repeat('ab', 32), 'salt' => str_repeat('cd', 32)]);
        $this->app->forgetInstance(ImageProcessor::class);
        Storage::fake('image_spool');
        $files = File::count();

        Livewire::test(BrandingSettings::class)
            ->set('data.'.SnsSettingKey::BrandFaviconFile->value, UploadedFile::fake()->image('icon.png', 64, 64))
            ->call('save')
            ->assertNotified(Notification::make()->danger()->title(ImageProcessorUnavailableException::userMessage()));

        $this->assertSame($files, File::count());
        $this->assertDatabaseMissing('sns_settings', ['key' => SnsSettingKey::BrandFaviconFile->value]);
    }

    /** @return array{0: File, 1: File} */
    private function storeCurrentImages(): array
    {
        $logo = app(FileUploader::class)->store(UploadedFile::fake()->image('logo.png', 32, 32), explicitVisibility: File::VISIBILITY_PUBLIC);
        $favicon = app(FileUploader::class)->store(UploadedFile::fake()->image('icon.png', 32, 32), explicitVisibility: File::VISIBILITY_PUBLIC);
        $this->setSnsSetting(SnsSettingKey::BrandLogoFile, $logo->name);
        $this->setSnsSetting(SnsSettingKey::BrandFaviconFile, $favicon->name);

        return [$logo, $favicon];
    }

    /** Noise, so the compressed data runs long enough to cut inside it. */
    private static function noisyPng(int $side): string
    {
        $image = imagecreatetruecolor($side, $side);
        mt_srand(786);
        for ($x = 0; $x < $side; $x++) {
            for ($y = 0; $y < $side; $y++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** A well-formed IHDR, so the header checks pass, followed by an IDAT that does not inflate. */
    private static function pngWithGarbageData(int $side): string
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $side, $side, 8, 2, 0, 0, 0))
            .$chunk('IDAT', str_repeat("\xA5\x5A", 256))
            .$chunk('IEND', '');
    }
}
