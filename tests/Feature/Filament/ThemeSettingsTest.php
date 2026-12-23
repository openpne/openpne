<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Branding\Actions\SaveBrandingSettings;
use App\Filament\Pages\ThemeSettings;
use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Files\SniffedType;
use App\Models\File;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ThemeSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_it_offers_the_default_skin_and_every_bundled_theme_by_its_header_name(): void
    {
        Livewire::test(ThemeSettings::class)
            ->assertOk()
            ->assertSee(__('OpenPNE 3 default skin'))
            ->assertSee('cerulean of Bootswatch')
            ->assertSee('cerulean(light) of Bootswatch')
            ->assertSet('data.'.SnsSettingKey::ClassicTheme->value, '');
    }

    public function test_the_copy_names_the_phone_surface_while_modern_is_served(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);

        Livewire::test(ThemeSettings::class)->assertSee('スマートフォンには届きません（スマートフォンからの閲覧は常にモダン）');
    }

    public function test_the_copy_drops_the_phone_sentence_under_classic_only(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);

        Livewire::test(ThemeSettings::class)
            ->assertSee('Google Fonts')
            ->assertDontSee('モダン');
    }

    public function test_saving_stores_the_directory_name_and_clears_the_cache(): void
    {
        Livewire::test(ThemeSettings::class)
            ->set('data.'.SnsSettingKey::ClassicTheme->value, 'cerulean-light')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('cerulean-light', DB::table('sns_settings')->where('key', SnsSettingKey::ClassicTheme->value)->value('value'));
        $this->assertSame('cerulean-light', app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme));

        Livewire::test(ThemeSettings::class)
            ->set('data.'.SnsSettingKey::ClassicTheme->value, '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('', app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme));
    }

    public function test_a_theme_not_on_disk_is_refused(): void
    {
        Livewire::test(ThemeSettings::class)
            ->set('data.'.SnsSettingKey::ClassicTheme->value, 'no-such-theme')
            ->call('save')
            ->assertHasErrors('data.'.SnsSettingKey::ClassicTheme->value);
    }

    public function test_the_logo_copy_names_no_surface_under_classic_only(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);

        Livewire::test(ThemeSettings::class)
            ->assertSee('会員画面のヘッダーに表示されます')
            ->assertSee('100×80')
            ->assertFormFieldVisible(SnsSettingKey::ClassicLogoFile->value)
            ->assertDontSee('モダン');
    }

    public function test_the_preview_follows_the_theme_picked_before_saving(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'classic-logo-token.png');
        $this->setSnsSetting(SnsSettingKey::CustomCss, '#Header h1{}');
        $logo = route('file.public', ['file' => 'classic-logo-token.png']);

        $page = Livewire::test(ThemeSettings::class)
            ->assertFormFieldExists(SnsSettingKey::ClassicTheme->value, checkFieldUsing: fn (Radio $field): bool => $field->isLive())
            ->assertSee('sandbox=""', false)
            ->assertSee('/cache/css/customizing.css')
            ->assertSee('title="ヘッダーのプレビュー"', false)
            ->assertSee('opSkinBasicPlugin/css/main.css')
            ->assertSee('#Header h1{background:transparent url(&quot;'.e($logo).'&quot;)', false)
            ->assertDontSee('navbar-inverse');

        $page->set('data.'.SnsSettingKey::ClassicTheme->value, 'cerulean')
            ->assertSee('opSkinThemePlugin/cerulean/css/main.css')
            ->assertSee('navbar-inverse')
            ->assertSee('title="ヘッダーのプレビュー（ふだんのページ）"', false)
            ->assertSee('title="ヘッダーのプレビュー（他の人のページ）"', false)
            ->assertSee('class=&quot;brand-logo&quot;', false)
            ->assertDontSee('opSkinBasicPlugin/css/main.css');

        $this->assertSame('', app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme));
    }

    public function test_removing_the_logo_deletes_it_and_leaves_branding_alone(): void
    {
        $file = app(FileUploader::class)->store(UploadedFile::fake()->image('logo.png', 64, 64), explicitVisibility: File::VISIBILITY_PUBLIC);
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, $file->name);
        $this->setSnsSetting(SnsSettingKey::BrandLogoFile, 'modern-logo-token');

        Livewire::test(ThemeSettings::class)
            ->assertFormFieldVisible('remove_classic_logo')
            ->fillForm(['remove_classic_logo' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('', DB::table('sns_settings')->where('key', SnsSettingKey::ClassicLogoFile->value)->value('value'));
        $this->assertNull(File::find($file->getKey()));
        $this->assertSame('modern-logo-token', DB::table('sns_settings')->where('key', SnsSettingKey::BrandLogoFile->value)->value('value'));
        $this->assertDatabaseMissing('sns_settings', ['key' => SnsSettingKey::BrandColor->value]);
    }

    public function test_a_theme_only_save_writes_no_branding_row(): void
    {
        Livewire::test(ThemeSettings::class)
            ->set('data.'.SnsSettingKey::ClassicTheme->value, 'cerulean')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('sns_settings', ['key' => SnsSettingKey::ClassicLogoFile->value]);
        $this->assertDatabaseMissing('sns_settings', ['key' => SnsSettingKey::BrandLogoFile->value]);
    }

    public function test_a_refused_logo_keeps_the_theme_unchanged(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'classic-logo-token.png');
        $this->mock(SaveBrandingSettings::class, fn ($mock) => $mock->shouldReceive('__invoke')->once()->andThrow(new ImageProcessingException));

        Livewire::test(ThemeSettings::class)
            ->fillForm([SnsSettingKey::ClassicTheme->value => 'cerulean', 'remove_classic_logo' => true])
            ->call('save')
            ->assertNotified(ImageProcessingException::userMessage());

        $this->assertSame('', app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme));
    }

    public function test_the_logo_upload_follows_the_configured_cap(): void
    {
        config()->set('openpne.images.max_upload_kilobytes', 123);

        Livewire::test(ThemeSettings::class)
            ->assertFormFieldExists(SnsSettingKey::ClassicLogoFile->value, checkFieldUsing: fn (FileUpload $field): bool => $field->getMaxSize() === 123
                && $field->getAcceptedFileTypes() === SniffedType::withRawNames(['image/jpeg', 'image/png', 'image/gif', 'image/webp']));
    }

    public function test_a_logo_over_the_dimension_cap_is_refused(): void
    {
        config()->set('openpne.images.max_upload_dimension', 50);

        Livewire::test(ThemeSettings::class)
            ->set('data.'.SnsSettingKey::ClassicLogoFile->value, UploadedFile::fake()->image('big.png', 64, 64))
            ->call('save')
            ->assertHasErrors();

        $this->assertDatabaseMissing('sns_settings', ['key' => SnsSettingKey::ClassicLogoFile->value]);
    }

    public function test_an_uploaded_logo_replaces_the_stored_one(): void
    {
        $old = app(FileUploader::class)->store(UploadedFile::fake()->image('old.png', 64, 64), explicitVisibility: File::VISIBILITY_PUBLIC);
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, $old->name);

        Livewire::test(ThemeSettings::class)
            ->set('data.'.SnsSettingKey::ClassicLogoFile->value, UploadedFile::fake()->image('new.png', 64, 64))
            ->call('save')
            ->assertHasNoErrors();

        $token = (string) DB::table('sns_settings')->where('key', SnsSettingKey::ClassicLogoFile->value)->value('value');
        $this->assertNotSame('', $token);
        $this->assertNotSame($old->name, $token);
        $this->assertNull(File::find($old->getKey()));
        $this->assertSame($token, File::sole()->name);
    }
}
