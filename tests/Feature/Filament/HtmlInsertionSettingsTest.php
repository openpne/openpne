<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\HtmlInsertionSettings;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HtmlInsertionSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.security.operator_raw_html' => true]);
        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    /** @return array<string, array{SurfaceMode, bool, bool}> */
    public static function sites(): array
    {
        return [
            'classic_default, raw' => [SurfaceMode::ClassicDefault, true, true],
            'modern_only, raw' => [SurfaceMode::ModernOnly, true, true],
            'classic_only, raw' => [SurfaceMode::ClassicOnly, true, false],
            'classic_default' => [SurfaceMode::ClassicDefault, false, false],
            'modern_only' => [SurfaceMode::ModernOnly, false, false],
        ];
    }

    #[DataProvider('sites')]
    public function test_the_screen_opens_only_in_raw_mode_where_modern_is_served(SurfaceMode $surface, bool $raw, bool $opens): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, $surface->value);
        config(['openpne.security.operator_raw_html' => $raw]);

        $this->get(HtmlInsertionSettings::getUrl())->assertStatus($opens ? 200 : 403);
    }

    public function test_a_screen_left_open_cannot_save_once_raw_mode_is_off(): void
    {
        $this->setSnsSetting(SnsSettingKey::ModernHtmlHead, '<meta name="kept">');
        $page = Livewire::test(HtmlInsertionSettings::class)->fillForm(['modern_html_head' => '<script>x()</script>']);

        config(['openpne.security.operator_raw_html' => false]);
        $page->call('save')->assertForbidden();

        $this->assertSame('<meta name="kept">', DB::table('sns_settings')->where('key', 'modern_html_head')->value('value'));
    }

    public function test_a_screen_left_open_cannot_save_once_the_site_turns_classic_only(): void
    {
        $page = Livewire::test(HtmlInsertionSettings::class)->fillForm(['modern_html_head' => '<script>x()</script>']);

        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly->value);
        $page->call('save')->assertForbidden();

        $this->assertNull(DB::table('sns_settings')->where('key', 'modern_html_head')->value('value'));
    }

    public function test_values_are_stored_verbatim_and_reach_the_service(): void
    {
        $head = "\n  <meta name=\"verify\" content=\"x\">\n";
        $body = "<script>\n  chat();\n</script>\n\n";
        $this->setSnsSetting(SnsSettingKey::ModernHtmlHead, '<meta name="old">');

        Livewire::test(HtmlInsertionSettings::class)
            ->fillForm(['modern_html_head' => $head, 'modern_html_body_end' => $body])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($head, DB::table('sns_settings')->where('key', 'modern_html_head')->value('value'));
        $this->assertSame($body, app(SnsSettingService::class)->get(SnsSettingKey::ModernHtmlBodyEnd));
    }

    public function test_the_bound_is_the_text_column_in_bytes(): void
    {
        $fits = str_repeat('あ', 21845);

        Livewire::test(HtmlInsertionSettings::class)
            ->fillForm(['modern_html_body_end' => $fits])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame($fits, DB::table('sns_settings')->where('key', 'modern_html_body_end')->value('value'));

        Livewire::test(HtmlInsertionSettings::class)
            ->fillForm(['modern_html_body_end' => $fits.'a'])
            ->call('save')
            ->assertHasErrors('data.modern_html_body_end');
    }

    public function test_a_modern_only_site_is_told_nothing_about_surfaces(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernOnly->value);

        Livewire::test(HtmlInsertionSettings::class)
            ->assertSee('管理画面を除く全画面')
            ->assertDontSee('モダン')
            ->assertDontSee('クラシック');
    }

    public function test_a_site_with_both_surfaces_is_told_how_the_two_differ(): void
    {
        Livewire::test(HtmlInsertionSettings::class)
            ->assertSee('管理画面を除くモダンの全画面')
            ->assertSee('ページを開くたびに走ります');
    }
}
