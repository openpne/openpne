<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Captcha\Captcha;
use App\Http\Middleware\PreventRequestForgery;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SecurityLog;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

/** What a visitor was refused and is worth a line (docs/internals/logging.md, "Refusals"). */
class RefusalLoggingTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    public function test_a_member_refused_at_the_admin_panel_is_logged(): void
    {
        $this->captureSecurityLog();
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/admin/members?q=secret')->assertForbidden();

        $records = $this->securityRecords('admin.refused');
        $this->assertCount(1, $records);
        $context = $records[0]['context'];
        $this->assertSame((string) $member->getKey(), $context['member_id']);
        $this->assertSame('GET', $context['method']);
        $this->assertSame('admin/members', $context['path']);
    }

    public function test_a_guest_and_an_administrator_leave_no_refusal(): void
    {
        $this->captureSecurityLog();

        $this->get('/admin')->assertRedirect(route('login'));
        $this->actingAsAdmin()->get('/admin')->assertOk();

        $this->assertCount(0, $this->securityRecords('admin.refused'));
    }

    public function test_a_refused_csrf_check_is_logged_with_where_it_came_from(): void
    {
        $this->captureSecurityLog();
        // The framework skips the check while tests run.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->post('/login', ['email' => 'a@example.com', 'password' => 'secret-one'], ['Origin' => 'https://elsewhere.example', 'Sec-Fetch-Site' => 'cross-site'])
            ->assertStatus(419);

        $records = $this->securityRecords('csrf.refused');
        $this->assertCount(1, $records);
        $context = $records[0]['context'];
        $this->assertSame('https://elsewhere.example', $context['origin']);
        $this->assertSame('cross-site', $context['fetch_site']);
        $this->assertStringNotContainsString('secret-one', (string) json_encode($context));
    }

    public function test_a_failed_captcha_is_logged_and_whether_it_was_answered(): void
    {
        $this->captureSecurityLog();
        app(SnsSettingService::class)->put(SnsSettingKey::CaptchaEnabled, true);

        $this->assertFalse(app(Captcha::class)->verify(null));
        $this->assertFalse(app(Captcha::class)->verify('not-a-solution'));

        $this->assertSame(['false', 'true'], array_map(fn (array $r) => $r['context']['answered'], $this->securityRecords('captcha.failed')));
    }

    public function test_one_address_gets_thirty_lines_a_minute(): void
    {
        $this->captureSecurityLog();
        app(SnsSettingService::class)->put(SnsSettingKey::CaptchaEnabled, true);

        for ($i = 0; $i < 35; $i++) {
            app(Captcha::class)->verify(null);
        }
        $records = $this->securityRecords('captcha.failed');
        $this->assertCount(30, $records);
        $this->assertSame([29 => 'true'], array_filter(array_map(fn (array $r) => $r['context']['more_left_out'] ?? null, $records)));

        $this->actingAs(Member::factory()->create())->get('/admin/members')->assertForbidden();
        $this->assertCount(1, $this->securityRecords('admin.refused'), 'One kind does not use up the lines of another.');

        request()->server->set('REMOTE_ADDR', '192.0.2.9');
        app(Captcha::class)->verify(null);
        $this->travel(61)->seconds();
        app(Captcha::class)->verify(null);
        $this->assertCount(32, $this->securityRecords('captcha.failed'));
    }

    public function test_a_count_that_cannot_be_kept_loses_no_line(): void
    {
        $this->captureSecurityLog();
        app(SnsSettingService::class)->put(SnsSettingKey::CaptchaEnabled, true);
        RateLimiter::partialMock()->shouldReceive('hit')->andThrow(new RuntimeException('cache down'));

        app(Captcha::class)->verify(null);

        $this->assertCount(1, $this->securityRecords('captcha.failed'));
    }

    public function test_no_captcha_line_while_the_captcha_is_off(): void
    {
        $this->captureSecurityLog();
        app(SnsSettingService::class)->put(SnsSettingKey::CaptchaEnabled, false);

        $this->assertTrue(app(Captcha::class)->verify(null));

        $this->assertCount(0, $this->securityRecords('captcha.failed'));
    }

    public function test_a_log_that_cannot_be_written_leaves_the_refusal_as_it_is(): void
    {
        app(SnsSettingService::class)->put(SnsSettingKey::CaptchaEnabled, true);
        // The whole folder, as when its owner is wrong: the application's own log is in it too.
        config([
            'logging.default' => 'broken',
            'logging.channels.broken' => ['driver' => 'single', 'path' => '/dev/null/laravel.log'],
            'logging.channels.security' => ['driver' => 'single', 'path' => '/dev/null/security.log'],
        ]);

        $this->actingAs(Member::factory()->create())->get('/admin/members')->assertForbidden();
        $this->assertFalse(app(Captcha::class)->verify(null));

        // Anyone can be refused, so a report each time would fill the application's log where that one can be written.
        $handler = Exceptions::fake();
        SecurityLog::refusal('admin.refused');
        $handler->assertNothingReported();
    }
}
