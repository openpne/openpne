<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\BrandingSettings;
use App\Files\FileUploader;
use App\Files\GeneratedIcon;
use App\Models\File;
use App\Services\SnsSettingService;
use App\Support\FaviconFallback;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The upload fields cannot be driven from a Livewire test (no real temp upload), so only the color
 * round-trip and the page's own state are asserted here.
 */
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

    public function test_saving_writes_every_branding_key(): void
    {
        Livewire::test(BrandingSettings::class)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_color', 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_logo_file', 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'classic_logo_file', 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'brand_favicon_file', 'value' => '']);
        // The fallback is the one key written only when it changes: the form sent its default.
        $this->assertSame(4, DB::table('sns_settings')->count());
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
        // Drift guard: the file fields and the removal toggles are the page's own state, not settings
        // keys, so this list is spelled out rather than derived from the Branding group.
        $actual = array_keys(Livewire::test(BrandingSettings::class)->get('data'));
        sort($actual);

        $expected = [
            SnsSettingKey::BrandColor->value,
            SnsSettingKey::BrandFaviconFallback->value,
            SnsSettingKey::BrandFaviconFile->value,
            SnsSettingKey::BrandLogoFile->value,
            'remove_brand_favicon',
            'remove_brand_logo',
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

        // The hidden remove switch set anyway: a hidden section's state must not reach the save.
        Livewire::test(BrandingSettings::class)
            ->fillForm([SnsSettingKey::BrandColor->value => '#2563eb', 'remove_brand_logo' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::BrandLogoFile->value, 'value' => 'kept-logo-token']);
    }

    public function test_saving_keeps_the_classic_logo(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'classic-logo-token');

        Livewire::test(BrandingSettings::class)
            ->fillForm(['remove_brand_logo' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => SnsSettingKey::ClassicLogoFile->value, 'value' => 'classic-logo-token']);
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
}
