<?php

declare(strict_types=1);

namespace Tests\Feature\AdminPanel;

use App\Auth\AdminEntry;
use App\Http\Middleware\LoadAdminRealmInFull;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

/** See docs/internals/administrators.md, "The panel's entry". */
class RequiredSecondFactorTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private const LEAD = 'This site opens the admin panel only to administrators with two-factor authentication. Set up a passkey or an authenticator app first.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.security.admin_two_factor_required' => true, 'openpne.surface_mode' => 'classic_only']);
        Notification::fake();
    }

    /** @return string the secret */
    private function setUpApp(Member $admin): string
    {
        $reply = $this->postJson('/member/reauth/mfa-setup', [
            'current_password' => 'password',
            'subject' => (string) (int) $admin->fresh()->mfa_setup_version,
        ])->assertCreated();
        $secret = (string) $reply->json('secret');
        $this->post('/member/config/mfa/confirm', [
            'reauth_grant' => $reply->json('grant'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertRedirect('/member/config?category=recoveryCodes');

        return $secret;
    }

    /** @param  array<string, string>  $proof */
    private function setUpPasskey(array $proof = []): void
    {
        $reply = $this->postJson('/member/reauth/passkey-add', ['current_password' => 'password'] + $proof)->assertCreated();
        $this->postJson('/member/config/passkeys', [
            'credential' => FakeAuthenticator::forApp()->attest($reply->json('options')),
            'reauth_grant' => $reply->json('grant'),
        ])->assertOk();
    }

    public function test_it_is_off_unless_the_host_turns_it_on(): void
    {
        $this->assertFalse((require config_path('openpne.php'))['security']['admin_two_factor_required']);

        config(['openpne.security.admin_two_factor_required' => false]);
        $this->actingAsAdmin();
        $this->get('/admin')->assertOk();
    }

    public function test_an_administrator_without_a_factor_is_led_to_set_one_up(): void
    {
        // A mark from before the host turned it on.
        $this->actingAsAdmin();

        $this->get('/admin/members')->assertRedirect(route('member.admin_entry'));
        $this->get(route('member.admin_entry'))->assertOk()
            ->assertSee(__(self::LEAD))
            ->assertSee('/member/config?category=passkey', false)
            ->assertSee('/member/config?category=mfa', false)
            ->assertDontSee('name="current_password"', false);
        $this->get(route('member.admin_entry', ['again' => 1]))->assertOk()->assertSee(__(self::LEAD));

        $this->post('/admin/locale/session', [], ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors'])->assertForbidden();

        $this->get('/')->assertOk();
    }

    public function test_the_admin_app_leads_there_as_well_and_saves_nothing(): void
    {
        $this->actingAsAdmin();
        $visit = ['X-Inertia' => 'true', LoadAdminRealmInFull::ADMIN_APP => '1'];

        $this->get('/admin/diary-settings')->assertRedirect(route('member.admin_entry'));
        $this->get('/admin/members', $visit)->assertStatus(409)->assertHeader('X-Inertia-Location', route('member.admin_entry'));
        $this->put('/admin/diary-settings', ['diary_search_enabled' => false], $visit)
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('member.admin_entry'));
        $this->assertDatabaseMissing('sns_settings', ['key' => 'diary_search_enabled']);
    }

    public function test_modern_leads_to_its_own_settings(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $this->actingAsAdmin();

        $this->get(route('member.admin_entry'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/admin-two-factor')
            ->where('passkeyUrl', route('member.config.passkeys.edit'))
            ->where('appUrl', route('member.config.mfa.edit')));
    }

    public function test_the_password_alone_enters_nothing(): void
    {
        $this->captureSecurityLog();
        $admin = $this->createAdmin();

        $this->get('/admin')->assertRedirect(route('login'));
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect(url('/admin'));
        $this->assertNull(session(AdminEntry::SESSION_KEY));
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));

        // A form drawn before the host turned it on.
        $this->post(route('member.admin_entry.store'), ['current_password' => 'password'])->assertRedirect(route('member.admin_entry'));
        $this->assertNull(session(AdminEntry::SESSION_KEY));
        $this->assertSame([], $this->securityRecords('admin.entered'));
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        return ['from a panel page' => ['/admin/members'], 'from the entry itself' => ['/member/admin-entry']];
    }

    #[DataProvider('ways')]
    public function test_setting_up_the_app_on_the_way_opens_the_panel_without_a_second_code(string $from): void
    {
        $this->captureSecurityLog();
        $this->logInMember($admin = $this->createAdmin());
        $this->get($from);
        $this->get(route('member.admin_entry'))->assertOk();

        $this->setUpApp($admin);

        $this->assertSame('second_factor_setup', $this->assertOneSecurityEvent('admin.entered')['via']);
        $this->get('/member/config?category=recoveryCodes')->assertOk()->assertSee(__('Open the admin panel'));
        $this->get('/admin')->assertOk();
    }

    public function test_setting_up_a_passkey_on_the_way_opens_the_panel_until_it_is_gone(): void
    {
        $this->logInMember($admin = $this->createAdmin());
        $this->get('/admin/members');

        $this->setUpPasskey();
        // The passkeys page moves on to the codes, and they lead to the page asked for.
        $this->followingRedirects()->get('/member/config?category=passkey')->assertOk()
            ->assertSee('href="'.url('/admin/members').'"', false);
        $this->get('/admin')->assertOk();

        $admin->passkeys()->delete();
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));
    }

    public function test_a_factor_added_after_the_entry_lapsed_does_not_open_it_again(): void
    {
        $this->captureSecurityLog();
        $this->logInMember($admin = $this->createAdmin());
        $this->get('/admin/members');
        $this->setUpPasskey();
        $this->get('/admin')->assertOk();

        $this->travel(5)->hours();
        $this->setUpPasskey(['recovery_code' => $admin->fresh()->recoveryCodes()[0]]);

        $this->assertOneSecurityEvent('admin.entered');
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));
    }

    public function test_a_set_up_not_on_the_way_leaves_the_entry_asking(): void
    {
        $this->logInMember($admin = $this->createAdmin());
        $this->setUpApp($admin);

        $this->assertNull(session(AdminEntry::SESSION_KEY));
        $this->get('/member/config?category=recoveryCodes')->assertOk()->assertDontSee(__('Open the admin panel'));
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));
        $this->get(route('member.admin_entry'))->assertOk()->assertDontSee(__(self::LEAD))->assertSee('name="current_password"', false);
    }

    public function test_with_the_requirement_off_a_set_up_opens_nothing(): void
    {
        config(['openpne.security.admin_two_factor_required' => false]);
        $this->logInMember($admin = $this->createAdmin());
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));

        $this->setUpApp($admin);

        $this->assertNull(session(AdminEntry::SESSION_KEY));
    }

    public function test_a_member_setting_up_a_factor_gets_no_mark(): void
    {
        $this->logInMember($member = Member::factory()->create())->withSession(['url.intended' => url('/admin')]);

        $this->setUpApp($member);

        $this->assertNull(session(AdminEntry::SESSION_KEY));
    }

    public function test_after_the_command_line_removes_the_factors_the_password_leads_to_a_new_set_up(): void
    {
        $this->logInMember($admin = $this->createAdmin());
        $this->get('/admin');
        $this->setUpApp($admin);
        $this->get('/admin')->assertOk();

        $this->artisan('openpne:member:disable-mfa', ['member' => $admin->email])->assertSuccessful();
        $this->flushSession();
        auth('member')->forgetUser();

        $this->get('/admin')->assertRedirect(route('login'));
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect(url('/admin'));
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));
        $this->get(route('member.admin_entry'))->assertOk()->assertSee(__(self::LEAD));

        $this->setUpApp($admin);
        $this->get('/admin')->assertOk();
    }
}
