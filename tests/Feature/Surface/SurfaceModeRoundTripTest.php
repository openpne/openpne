<?php

declare(strict_types=1);

namespace Tests\Feature\Surface;

use App\Models\Gadget;
use App\Models\GadgetConfig;
use App\Models\Member;
use App\Models\Navigation;
use App\Services\GadgetService;
use App\Services\NavigationService;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Switching the surface mode only changes which surface is served: nothing a mode hides is lost. */
class SurfaceModeRoundTripTest extends TestCase
{
    use RefreshDatabase;

    private const DESKTOP = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36'];

    private const PHONE = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Mobile Safari/537.36'];

    public function test_every_switch_and_the_way_back_keep_member_choices_and_both_surfaces_settings(): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $this->artisan('openpne:surface-mode classic_default')->assertSuccessful();

        $classic = Member::factory()->create();
        $classic->setPreferredSurface(Surface::Classic);
        $modern = Member::factory()->create();
        $modern->setPreferredSurface(Surface::Modern);
        $undecided = Member::factory()->create();
        $switcher = Member::factory()->create();

        foreach (['pc_html_top' => '<p>TOP-SLOT</p>', 'customizing_css' => 'body{color:red}',
            'login_message' => 'LOGIN-MESSAGE', 'home_notice' => 'HOME-NOTICE'] as $key => $value) {
            DB::table('sns_settings')->updateOrInsert(['key' => $key], ['value' => $value]);
        }
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'top', 'name' => 'informationBox', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'value', 'value' => '<p>GADGET-BOX</p>']);
        app(GadgetService::class)->clearCache();
        $nav = Navigation::create(['type' => 'secure_global', 'uri' => '/friend/list', 'sort_order' => 60]);
        $nav->setTranslation('en', 'NAV-ITEM');
        $nav->setTranslation('ja', 'NAV-ITEM');
        app(NavigationService::class)->clearCache();

        $before = $this->snapshot($switcher);
        $this->assertRendersBothSurfacesSettings($undecided);

        $expected = [
            'modern_only' => ['modern', 'modern', 'modern', 'modern', 'modern', 'modern', 'modern', 'modern'],
            'classic_only' => ['classic', 'classic', 'classic', 'classic', 'classic', 'classic', 'classic', 'classic'],
            'modern_default' => ['classic', 'modern', 'modern', 'modern', 'modern', 'modern', 'modern', 'modern'],
            'classic_default' => ['classic', 'modern', 'modern', 'modern', 'classic', 'modern', 'classic', 'modern'],
        ];
        foreach (['modern_only', 'classic_only', 'modern_default', 'modern_only', 'classic_default'] as $mode) {
            $this->artisan("openpne:surface-mode {$mode}")->assertSuccessful();

            $this->assertSame($expected[$mode], $this->surfaces($classic, $modern, $undecided), $mode);
            $single = ! in_array($mode, ['classic_default', 'modern_default'], true);
            $this->actingAs($switcher)->post('/member/config/surface', ['preferred_surface' => 'classic'], self::DESKTOP)
                ->assertStatus($single ? 403 : 302);
            $switcher->resetPreferredSurface();
        }

        $this->assertSame($before, $this->snapshot($switcher));
        $this->assertRendersBothSurfacesSettings($undecided);
    }

    /** @return list<string> desktop + phone for each member, then a guest's login screen on both */
    private function surfaces(Member ...$members): array
    {
        $out = [];
        foreach ($members as $member) {
            foreach ([self::DESKTOP, self::PHONE] as $client) {
                $out[] = $this->kind($this->actingAs($member)->get('/friend/list', $client));
            }
        }
        auth('member')->logout();
        foreach ([self::DESKTOP, self::PHONE] as $client) {
            $out[] = $this->kind($this->get('/login', $client));
        }

        return $out;
    }

    private function kind(TestResponse $response): string
    {
        $html = (string) $response->assertOk()->getContent();
        $modern = str_contains($html, 'data-page=');
        $this->assertNotSame($modern, str_contains($html, '<div id="Body">'), 'neither or both surfaces');

        return $modern ? 'modern' : 'classic';
    }

    private function assertRendersBothSurfacesSettings(Member $member): void
    {
        $this->actingAs($member)->get('/', self::DESKTOP)
            ->assertOk()
            ->assertSee('<p>TOP-SLOT</p>', false)
            ->assertSee('<p>GADGET-BOX</p>', false)
            ->assertSee('NAV-ITEM')
            ->assertSee('customizing.css', false);
        $this->actingAs($member)->get('/', self::PHONE)
            ->assertOk()
            ->assertSee('HOME-NOTICE');
        auth('member')->logout();
        $this->get('/login', self::PHONE)->assertSee('LOGIN-MESSAGE');
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(Member $exclude): array
    {
        $rows = static fn (string $table, string $order) => DB::table($table)->orderBy($order)->get()->map(fn ($r) => (array) $r)->all();

        return [
            'sns_settings' => DB::table('sns_settings')->where('key', '!=', 'surface_mode')->orderBy('key')->get()->map(fn ($r) => (array) $r)->all(),
            'member_preferences' => DB::table('member_preferences')->where('member_id', '!=', $exclude->getKey())->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'gadgets' => $rows('gadgets', 'id'),
            'gadget_configs' => $rows('gadget_configs', 'id'),
            'navigations' => $rows('navigations', 'id'),
            'navigation_translations' => $rows('navigation_translations', 'lang'),
        ];
    }
}
