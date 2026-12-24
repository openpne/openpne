<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Features\Branding\Actions\SaveBrandingSettings;
use App\Files\FileUploader;
use App\Files\ImageProcessingException;
use App\Models\AdminOperation;
use App\Models\File;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ThemeSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/theme-settings';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    public function test_it_offers_the_default_skin_and_every_bundled_theme_by_its_header_name(): void
    {
        $field = $this->props()['sections'][0]['fields'][0];

        $this->assertSame('', $field['value']);
        $this->assertSame(
            ['' => __('OpenPNE 3 default skin'), 'bootstrap' => 'bootstrap', 'cerulean' => 'cerulean', 'cerulean-light' => 'cerulean-light'],
            array_column($field['options'], 'label', 'value'),
        );
        $this->assertStringContainsString('cerulean(light) of Bootswatch', $field['options'][3]['description']);
    }

    public function test_a_theme_is_stored_and_taken_back_and_nothing_else_is_written(): void
    {
        foreach (['cerulean-light', ''] as $theme) {
            $this->put(self::URL, ['classic_theme' => $theme])->assertSessionHasNoErrors()->assertRedirect(self::URL);
            $this->assertSame($theme, app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme));
        }
        $this->assertDatabaseMissing('sns_settings', ['key' => 'classic_logo_file']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'brand_color']);

        $this->put(self::URL, ['classic_theme' => 'no-such-theme'])->assertSessionHasErrors('classic_theme');
    }

    /** The upgrade keeps the name of a theme that is not there, and `openpne:verify-upgrade` reports it until one is chosen. */
    public function test_a_save_accepts_the_default_skin_shown_for_a_theme_that_is_gone(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicTheme, 'cerulean');
        DB::table('sns_settings')->where('key', 'classic_theme')->update(['value' => 'mytheme']);
        app(SnsSettingService::class)->clearCache();
        $this->assertSame('', $this->props()['sections'][0]['fields'][0]['value']);

        $this->put(self::URL, [])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'classic_theme', 'value' => '']);
    }

    /** Framed apart: the theme's stylesheets must not reach the admin page. */
    public function test_the_header_is_shown_under_every_theme_with_the_stored_logo_and_css(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'classic-logo-token.png');
        $this->setSnsSetting(SnsSettingKey::CustomCss, '#Header h1{}');
        $logo = route('file.public', ['file' => 'classic-logo-token.png']);

        $headers = array_column($this->props()['logo']['headers'], 'frames', 'theme');

        $this->assertCount(1, $headers['']);
        $this->assertStringContainsString('opSkinBasicPlugin/css/main.css', $headers['']['0']['html']);
        $this->assertStringContainsString('#Header h1{background:transparent url("'.$logo.'")', $headers['']['0']['html']);
        $this->assertStringContainsString('/cache/css/customizing.css', $headers['']['0']['html']);
        $this->assertCount(2, $headers['cerulean']);
        $this->assertStringContainsString('opSkinThemePlugin/cerulean/css/main.css', $headers['cerulean'][0]['html']);
        $this->assertStringContainsString('class="brand-logo"', $headers['cerulean'][0]['html']);
        $this->assertStringNotContainsString('navbar-inverse', $headers['cerulean'][0]['html']);
        $this->assertStringContainsString('navbar-inverse', $headers['cerulean'][1]['html']);
    }

    public function test_a_logo_is_uploaded_replaced_and_removed_with_its_file(): void
    {
        $this->setSnsSetting(SnsSettingKey::BrandLogoFile, 'modern-logo-token');
        $stored = fn (): string => app(SnsSettingService::class)->get(SnsSettingKey::ClassicLogoFile);
        // As the page sends it: PHP reads a file from a POST alone.
        $upload = fn () => $this->post(self::URL, ['_method' => 'put', 'classic_logo_file' => UploadedFile::fake()->image('logo.png', 64, 64)])->assertSessionHasNoErrors();

        $upload();
        $first = $stored();
        $this->assertTrue($this->props()['logo']['stored']);
        $upload();
        $this->assertNotSame($first, $stored());
        $this->assertSame($stored(), File::query()->sole()->name);

        $this->put(self::URL, ['remove_classic_logo' => true])->assertSessionHasNoErrors();
        $this->assertSame(['', 0], [$stored(), File::query()->count()]);
        $this->assertSame('modern-logo-token', app(SnsSettingService::class)->get(SnsSettingKey::BrandLogoFile));
        $this->assertSame(['classic_logo_file'], AdminOperation::query()->latest('id')->first()->details['items']);
    }

    public function test_a_refused_logo_keeps_the_theme_and_the_logo(): void
    {
        $old = app(FileUploader::class)->store(UploadedFile::fake()->image('old.png', 40, 40), explicitVisibility: File::VISIBILITY_PUBLIC);
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, $old->name);
        config(['openpne.images.max_upload_dimension' => 50]);
        $save = fn (int $side) => $this->put(self::URL, ['classic_theme' => 'cerulean', 'classic_logo_file' => UploadedFile::fake()->image('new.png', $side, $side)]);

        $save(64)->assertSessionHasErrors('classic_logo_file');
        config(['openpne.images.max_upload_kilobytes' => 1]);
        $this->put(self::URL, ['classic_logo_file' => UploadedFile::fake()->image('new.png', 32, 32)->size(2)])->assertSessionHasErrors('classic_logo_file');
        config(['openpne.images.max_upload_kilobytes' => 1024]);
        $this->mock(SaveBrandingSettings::class, fn ($mock) => $mock->shouldReceive('__invoke')->once()->andThrow(new ImageProcessingException));
        $save(32)->assertSessionHasErrors(['classic_logo_file' => ImageProcessingException::userMessage()]);

        $this->assertSame('', app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme));
        $this->assertSame($old->name, app(SnsSettingService::class)->get(SnsSettingKey::ClassicLogoFile));
        $this->assertModelExists($old);
    }

    /** @return array<string, mixed> */
    private function props(): array
    {
        $props = [];
        $this->get(self::URL)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->component('theme-settings', false)->toArray()['props'];
        });

        return $props;
    }
}
