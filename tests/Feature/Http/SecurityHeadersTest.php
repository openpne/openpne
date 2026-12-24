<?php

namespace Tests\Feature\Http;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_baseline_security_headers_are_present(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'")
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    }

    public function test_the_admin_panel_ships_the_baseline_headers(): void
    {
        $this->actingAsAdmin()
            ->get('/admin')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'")
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    }

    public function test_an_admin_redirect_for_a_guest_still_ships_the_headers(): void
    {
        $this->get('/admin')
            ->assertRedirect(route('login'))
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'");
    }

    /** Answers given outside the `web` group, or before a route is found. */
    #[DataProvider('answersOutsideTheWebGroup')]
    public function test_an_answer_outside_the_web_group_ships_the_headers(string $method, string $uri, int $status): void
    {
        config(['openpne.security.force_https' => true]);

        $this->call($method, $uri)
            ->assertStatus($status)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    /** @return array<string, array{string, string, int}> */
    public static function answersOutsideTheWebGroup(): array
    {
        return [
            'health' => ['GET', 'https://localhost/up', 200],
            'security.txt' => ['GET', 'https://localhost/.well-known/security.txt', 200],
            'no such address' => ['GET', 'https://localhost/no-such-address', 404],
            'method not allowed' => ['PUT', 'https://localhost/login', 405],
            'the MCP endpoint' => ['POST', 'https://localhost/mcp', 401],
        ];
    }

    public function test_the_maintenance_page_ships_the_headers(): void
    {
        // Not `artisan down`, whose file would close the site to the tests running beside this one.
        $this->mock(MaintenanceMode::class, function (MockInterface $mode): void {
            $mode->shouldReceive('active')->andReturnTrue();
            $mode->shouldReceive('data')->andReturn([]);
        });

        $this->get('/login')->assertStatus(503)->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_cross_origin_resource_policy_is_not_set(): void
    {
        // Deliberately omitted: web-public avatars and banners are served for cross-origin
        // embedding, which CORP: same-origin would break.
        $this->get('/login')->assertHeaderMissing('Cross-Origin-Resource-Policy');
        $this->actingAsAdmin()->get('/admin')->assertHeaderMissing('Cross-Origin-Resource-Policy');
    }

    public function test_hsts_is_absent_without_force_https(): void
    {
        // force_https defaults off outside production, so no Strict-Transport-Security in testing.
        $this->assertFalse(config('openpne.security.force_https'));
        $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_token_screens_send_no_referrer(): void
    {
        $this->get('/login')->assertHeader('Referrer-Policy', 'no-referrer');     // Fortify route
        $this->get('/register')->assertHeader('Referrer-Policy', 'no-referrer');  // registration group
        $this->get('/reset-password/faketoken?email=a@example.com')             // token in the URL
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_non_auth_pages_use_the_softer_referrer_default(): void
    {
        Route::middleware('web')->get('/__sec_probe', fn () => 'ok');

        $this->get('/__sec_probe')->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_a_permanent_redirect_carrying_the_session_cookie_is_kept_out_of_shared_caches(): void
    {
        Route::middleware('web')->get('/__sec_308', fn () => redirect('/', 308));
        Route::middleware('web')->get('/__sec_301', fn () => redirect('/', 301));

        foreach (['/__sec_308', '/__sec_301', '/userAgreement'] as $url) {
            $response = $this->get($url);

            $this->assertContains($response->getStatusCode(), [301, 308], $url);
            $this->assertNotSame([], $response->headers->getCookies(), $url);
            $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'), $url);
        }
    }

    public function test_a_redirect_without_cookies_keeps_the_framework_default(): void
    {
        Route::middleware(SecurityHeaders::class)->get('/__sec_bare_308', fn () => redirect('/', 308));

        $response = $this->get('/__sec_bare_308');

        $this->assertSame([], $response->headers->getCookies());
        $this->assertFalse($response->headers->has('Cache-Control'));
    }

    public function test_a_policy_the_route_names_is_left_alone(): void
    {
        Route::middleware('web')->get('/__sec_public', fn () => redirect('/', 308, ['Cache-Control' => 'public, max-age=60']));

        $response = $this->get('/__sec_public');

        $this->assertNotSame([], $response->headers->getCookies());
        $this->assertSame('max-age=60, public', $response->headers->get('Cache-Control'));
    }

    public function test_spoofed_forwarded_for_is_ignored_without_a_trusted_proxy(): void
    {
        Route::middleware('web')->get('/__sec_ip', fn () => request()->ip());

        // TRUSTED_PROXIES is empty in tests, so the proxy is untrusted and the forwarded header
        // must not move the resolved client IP — the guard against accidentally trusting all proxies.
        $this->get('/__sec_ip', ['X-Forwarded-For' => '203.0.113.9'])
            ->assertOk()
            ->assertSee('127.0.0.1');
    }

    public function test_the_consent_screen_keeps_the_baseline_policy_beside_the_packages_own(): void
    {
        // laravel/mcp goes by the route's name.
        Route::middleware('web')->get('/__sec_consent', fn () => 'ok')->name('passport.authorizations.probe');
        Route::getRoutes()->refreshNameLookups();

        $this->assertContains(
            "frame-ancestors 'none'; base-uri 'self'",
            $this->get('/__sec_consent')->headers->all('content-security-policy'),
        );
    }
}
