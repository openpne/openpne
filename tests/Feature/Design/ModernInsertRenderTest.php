<?php

declare(strict_types=1);

namespace Tests\Feature\Design;

use App\Models\Member;
use App\Support\LayoutHook;
use App\Support\LayoutHooks;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesViteAsset;
use Tests\TestCase;

class ModernInsertRenderTest extends TestCase
{
    use FakesViteAsset;
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeViteAsset();
        config(['openpne.security.operator_raw_html' => true]);
        $this->setSnsSetting(SnsSettingKey::ModernHtmlHead, '<meta name="modern-head-insert" content="1">');
        $this->setSnsSetting(SnsSettingKey::ModernHtmlBodyEnd, '<script id="modern-body-insert"></script>');
        app(LayoutHooks::class)->register(LayoutHook::ModernHead, fn (): string => '<meta name="hook-head">');
        app(LayoutHooks::class)->register(LayoutHook::ModernBodyEnd, fn (): string => '<script id="hook-body"></script>');
    }

    public function test_the_login_screen_prints_both_inserts_ahead_of_the_package_hooks(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);

        $html = $this->get('/login')->assertOk()->getContent();

        $head = substr($html, 0, (int) strpos($html, '</head>'));
        $this->assertStringContainsString('<meta name="modern-head-insert" content="1">', $head);
        $this->assertLessThan(strpos($head, 'hook-head'), strpos($head, 'modern-head-insert'));

        $body = substr($html, (int) strpos($html, '<body'));
        $this->assertLessThan(strpos($body, 'modern-body-insert'), strpos($body, 'id="app"'));
        $this->assertLessThan(strpos($body, 'hook-body'), strpos($body, 'modern-body-insert'));
    }

    public function test_a_phone_on_a_classic_default_site_gets_them_on_a_signed_in_page(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');

        $html = $this->get('/', ['User-Agent' => self::PHONE])->assertOk()->getContent();

        $this->assertStringContainsString('modern-head-insert', $html);
        $this->assertStringContainsString('modern-body-insert', $html);
    }

    public function test_the_classic_shell_prints_neither(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<!-- Container -->', $html);
        $this->assertStringNotContainsString('modern-head-insert', $html);
        $this->assertStringNotContainsString('modern-body-insert', $html);
    }

    public function test_stored_inserts_stay_out_without_raw_mode(): void
    {
        config(['openpne.surface_mode' => 'modern_only', 'openpne.security.operator_raw_html' => false]);

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('hook-head', $html);
        $this->assertStringNotContainsString('modern-head-insert', $html);
        $this->assertStringNotContainsString('modern-body-insert', $html);
    }
}
