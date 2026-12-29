<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\AdminApp;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/** The box over the sidebar (docs/internals/admin-navigation.md, "Page chrome"). */
class FinderTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_screen_has_other_words_and_no_word_is_left_without_a_screen(): void
    {
        $slugs = array_map(static fn (string $screen): string => $screen::slug(), AdminApp::SCREENS);
        sort($slugs);

        foreach (['en', 'ja'] as $locale) {
            $words = Lang::get('finder', locale: $locale);
            ksort($words);
            $this->assertSame($slugs, array_keys($words), $locale);
        }
    }

    public function test_it_leads_to_the_settings_inside_the_screens(): void
    {
        $answer = $this->actingAsAdmin()->getJson('/admin/finder')->assertOk();

        $urls = array_column($answer->json('places'), 'url');
        $this->assertContains(url('/admin/registration-settings#'.SnsSettingKey::CaptchaEnabled->value), $urls);
        $this->assertContains(url('/admin/sns-base-settings#'.SnsSettingKey::SurfaceMode->value), $urls);
        $this->assertContains(url('/admin/look#home'), $urls);
        $this->assertSame($urls, array_values(array_filter($urls, AdminApp::serves(...))));
        $screens = array_column($answer->json('screens'), null, 'url');
        $this->assertCount(count(AdminApp::SCREENS) - count(array_filter(AdminApp::SCREENS, static fn (string $screen): bool => ! $screen::canAccess())), $screens);
        $this->assertSame(__('Settings').' › '.__('Registration and members'), $screens[url('/admin/registration-settings')]['within']);
        $this->assertNull($screens[url('/admin')]['within']);
        $answer->assertJsonPath('records.0.url', url('/admin/members'));
    }

    public function test_it_leaves_out_what_the_site_does_not_open(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ModernOnly->value);

        $answer = $this->actingAsAdmin()->getJson('/admin/finder')->assertOk();

        $this->assertNotContains(url('/admin/theme-settings'), array_column($answer->json('screens'), 'url'));
        $this->assertSame([], array_filter(array_column($answer->json('places'), 'url'), static fn (string $url): bool => str_contains($url, 'theme-settings')));
    }

    public function test_it_names_what_the_look_screen_holds_on_a_classic_site(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly->value);

        $places = array_filter($this->actingAsAdmin()->getJson('/admin/finder')->assertOk()->json('places'), static fn (array $place): bool => str_contains($place['url'], '/admin/look'));

        $this->assertSame([SnsSettingKey::BrandColor->label(), SnsSettingKey::BrandFaviconFile->label()], array_column($places, 'label'));
    }

    public function test_it_is_for_administrators(): void
    {
        $this->actingAs(Member::factory()->create(), 'member')->getJson('/admin/finder')->assertForbidden();
    }
}
