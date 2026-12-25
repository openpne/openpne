<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Admin\AdminApp;
use App\Models\Member;
use App\Support\LayoutHook;
use App\Support\LayoutHooks;
use App\Support\ScriptPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/** docs/internals/security.md, "Scripts of a page". */
class ScriptPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const string BASELINE = "frame-ancestors 'none'; base-uri 'self'";

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
    }

    public function test_every_script_of_a_modern_page_carries_the_nonce_its_header_names(): void
    {
        app(LayoutHooks::class)->register(LayoutHook::ModernHead, static fn (): string => '<script '.ScriptPolicy::attribute().'>1</script>');
        app(LayoutHooks::class)->register(LayoutHook::ModernBodyEnd, static fn (): string => '<script '.ScriptPolicy::attribute().'>2</script>');

        $this->assertNotSame($this->nonce('/login'), $this->nonce('/login'));

        $this->actingAs(Member::factory()->create(), 'member');
        $this->nonce('/dashboard');
    }

    /** Raw mode opens every screen, and takes the policy from the Modern pages alone. */
    public function test_so_does_every_script_of_an_admin_screen(): void
    {
        $this->actingAsAdmin();
        $this->nonce('/admin');

        // The proposals have a screen once an AI account may make them.
        Member::factory()->aiAccount()->create()->forceFill(['proposes_since' => now()])->save();
        config(['openpne.security.operator_raw_html' => true]);
        foreach (AdminApp::SCREENS as $screen) {
            $this->nonce($screen::getUrl());
        }
    }

    public function test_the_preview_of_the_look_has_the_policy_of_the_page_it_shows(): void
    {
        $this->actingAsAdmin();
        $this->nonce('/admin/look/preview', "'self'");
        $this->nonce('/admin/look/preview?page=login', "'self'");

        config(['openpne.security.operator_raw_html' => true]);
        $this->get('/admin/look/preview')->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'; base-uri 'self'");
    }

    public function test_a_modern_page_has_none_where_administrators_write_raw_html(): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $this->freshRequestState();

        $this->get('/login')->assertOk()->assertHeader('Content-Security-Policy', self::BASELINE)->assertDontSee('nonce="', false);
    }

    public function test_a_classic_page_has_none(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get('/')->assertOk()
            ->assertHeader('Content-Security-Policy', self::BASELINE)->assertDontSee('nonce="', false);
    }

    public function test_an_error_page_in_place_of_a_modern_page_that_broke_has_none(): void
    {
        Route::middleware('web')->get('/breaks', function (): never {
            ScriptPolicy::open();
            throw new RuntimeException('Half way through the page.');
        });
        config(['app.debug' => false]);

        $this->get('/breaks')->assertStatus(500)->assertHeader('Content-Security-Policy', self::BASELINE);
    }

    public function test_a_head_request_names_the_policy_of_the_page(): void
    {
        $this->assertStringContainsString("'strict-dynamic'", (string) $this->head('/login')->assertOk()->headers->get('Content-Security-Policy'));
    }

    private function nonce(string $address, string $framedBy = "'none'"): string
    {
        $response = $this->get($address)->assertOk();
        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/^frame-ancestors {$framedBy}; base-uri 'self'; script-src 'nonce-(\w{40})' 'strict-dynamic'; object-src 'none'$/", $policy, $named), "{$address}: {$policy}");

        preg_match_all('/<script\b(?![^>]*type="application\/json")[^>]*>/', (string) $response->getContent(), $scripts);
        $this->assertNotEmpty($scripts[0], $address);
        foreach ($scripts[0] as $script) {
            $this->assertStringContainsString("nonce=\"{$named[1]}\"", $script, $address);
        }

        $this->assertDoesNotMatchRegularExpression('/<[a-z][^>]*\son[a-z]+="/', (string) $response->getContent(), "{$address}: the policy stops it.");

        return $named[1];
    }
}
