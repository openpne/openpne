<?php

namespace Tests\Feature\Classic;

use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassicBrandLogoTest extends TestCase
{
    use RefreshDatabase;

    private function logoUrl(): string
    {
        return route('file.public', ['file' => 'brand-logo-token.png']);
    }

    private function home(): string
    {
        return (string) $this->actingAs(Member::factory()->create())->get('/')->assertOk()->getContent();
    }

    public function test_the_default_skin_paints_the_logo_over_its_own_between_the_skin_and_the_custom_css(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'brand-logo-token.png');
        $this->setSnsSetting(SnsSettingKey::CustomCss, 'body{}');

        $html = $this->home();

        $style = '<style>#Header h1{background:transparent url("'.$this->logoUrl().'") no-repeat center/contain}</style>';
        $positions = [strpos($html, 'opSkinBasicPlugin/css/main.css'), strpos($html, $style), strpos($html, '/cache/css/customizing.css')];
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'the logo rule follows the skin and precedes the custom CSS');
        $this->assertStringContainsString('<h1 id="logo"><a href="'.url('/').'">', $html);
        $this->assertStringNotContainsString('brand-logo', str_replace('brand-logo-token', '', $html));
    }

    public function test_a_theme_shows_the_logo_beside_the_site_name(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'brand-logo-token.png');
        $this->setSnsSetting(SnsSettingKey::ClassicTheme, 'cerulean');
        $this->setSnsSetting(SnsSettingKey::CustomCss, 'body{}');

        $html = $this->home();

        $this->assertStringContainsString('<a href="'.url('/').'" class="brand"><img src="'.$this->logoUrl().'" alt="" class="brand-logo">'.e(sns_name()).'</a>', $html);
        $this->assertNotFalse($style = strpos($html, '<style>.brand-logo{'));
        $this->assertLessThan(strpos($html, '/cache/css/customizing.css'), $style, 'the logo rule precedes the custom CSS');
        $this->assertStringNotContainsString('#Header h1{', $html);
    }

    public function test_a_guest_page_shows_the_logo_too(): void
    {
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'brand-logo-token.png');
        $this->setSnsSetting(SnsSettingKey::ClassicTheme, 'cerulean');

        $this->get(route('login'))->assertOk()->assertSee('<img src="'.$this->logoUrl().'" alt="" class="brand-logo">', false);
    }

    public function test_without_a_logo_both_headers_stay_as_they_were(): void
    {
        $html = $this->home();
        $this->assertStringNotContainsString('#Header h1{', $html);

        $this->setSnsSetting(SnsSettingKey::ClassicTheme, 'cerulean');
        $html = $this->home();
        $this->assertStringContainsString('<a href="'.url('/').'" class="brand">'.e(sns_name()).'</a>', $html);
        $this->assertStringNotContainsString('brand-logo', $html);
    }

    public function test_the_modern_logo_stays_out_of_the_classic_header(): void
    {
        $this->setSnsSetting(SnsSettingKey::BrandLogoFile, 'modern-logo-token.png');

        $this->assertStringNotContainsString('modern-logo-token', $this->home());

        $this->setSnsSetting(SnsSettingKey::ClassicTheme, 'cerulean');
        $this->assertStringNotContainsString('modern-logo-token', $this->home());
    }

    public function test_the_classic_logo_stays_out_of_modern(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernOnly);
        $this->setSnsSetting(SnsSettingKey::ClassicLogoFile, 'brand-logo-token.png');

        $response = $this->actingAs(Member::factory()->create())->get('/')->assertOk();

        $this->assertStringNotContainsString('brand-logo-token', (string) $response->getContent());
    }
}
