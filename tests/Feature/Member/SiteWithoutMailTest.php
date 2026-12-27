<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Features\Auth\RegistrationMode;
use App\Features\Member\Events\MemberWithdrawn;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\InviteLink;
use App\Models\Member;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use App\Support\SiteMail;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsAdmin;
use Tests\TestCase;

/** docs/installing.md, "A site that sends no mail". */
class SiteWithoutMailTest extends TestCase
{
    use ActsAsAdmin;
    use RefreshDatabase;

    private const PASSWORD = 'sufficiently-long-pw';

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.mail_enabled' => false, 'openpne.surface_mode' => 'modern_only']);
    }

    private function mode(RegistrationMode $mode): void
    {
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, $mode->value);
    }

    private function link(Member $maker, bool $withoutEmail = true): InviteLink
    {
        return InviteLink::forceCreate(['member_id' => $maker->id, 'token' => str_repeat('a', 24), 'max_uses' => 1, 'without_email' => $withoutEmail,
            'expires_at' => now()->addDay(), 'created_at' => now()]);
    }

    /** @return array<string, array{string, bool}> */
    public static function flags(): array
    {
        return ['false' => ['false', false], 'off' => ['off', false], 'no' => ['no', false], '0' => ['0', false], 'a slip' => ['flase', false],
            'true' => ['true', true], 'on' => ['on', true], '1' => ['1', true]];
    }

    #[DataProvider('flags')]
    public function test_only_a_clear_yes_lets_mail_out(string $value, bool $sends): void
    {
        $mailer = $_SERVER['MAIL_MAILER'] ?? null;
        $_SERVER['OPENPNE_MAIL_ENABLED'] = $value;
        $_SERVER['MAIL_MAILER'] = 'smtp';
        try {
            $this->assertSame($sends, (require config_path('openpne.php'))['mail_enabled']);
            $this->assertSame($sends ? 'smtp' : 'array', (require config_path('mail.php'))['default']);
        } finally {
            unset($_SERVER['OPENPNE_MAIL_ENABLED'], $_SERVER['MAIL_MAILER']);
            if ($mailer !== null) {
                $_SERVER['MAIL_MAILER'] = $mailer;
            }
        }
    }

    public function test_open_registration_works_as_by_invitation(): void
    {
        $this->mode(RegistrationMode::Open);

        $this->assertSame(RegistrationMode::Invite, RegistrationMode::current());
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['email' => 'new@example.com'])->assertNotFound();
        config(['openpne.mail_enabled' => true]);
        $this->get('/register')->assertOk();
    }

    public function test_a_link_that_would_mail_is_closed(): void
    {
        $link = $this->link(Member::factory()->create(), withoutEmail: false);

        $this->get("/invite/{$link->token}")->assertRedirect('/login');
        $this->post("/invite/{$link->token}", ['email' => 'new@example.com'])->assertRedirect('/login');
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_the_page_of_a_link_says_that_administrators_may_change_what_is_entered_while_they_may(): void
    {
        $link = $this->link(Member::factory()->administrator()->create());
        $this->get("/invite/{$link->token}")->assertInertia(fn (Assert $page) => $page->component('auth/join')->where('administratorsEdit', false)->etc());

        $this->setSnsSetting(SnsSettingKey::AdministratorsEditMembers, true);
        $this->get("/invite/{$link->token}")->assertInertia(fn (Assert $page) => $page->where('administratorsEdit', true)->etc());

        config(['openpne.surface_mode' => 'classic_only']);
        $this->get("/invite/{$link->token}")->assertSee('You are told in your notifications when they do.');
    }

    public function test_an_administrator_invites_by_link_where_members_may_not(): void
    {
        $this->mode(RegistrationMode::AdminOnly);
        $member = Member::factory()->create();
        $admin = Member::factory()->administrator()->create();
        $this->actingAs($member, 'member')->get('/invite')->assertNotFound();
        $this->actingAs($admin, 'member')->get('/invite')->assertOk();

        $this->app['auth']->guard('member')->logout();
        $link = $this->link($admin);
        $join = fn (string $id) => $this->post("/invite/{$link->token}/join", ['login_id' => $id, 'name' => $id, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        $this->get("/invite/{$link->token}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/join'));
        $link->update(['member_id' => $member->id]);
        $this->get("/invite/{$link->token}")->assertRedirect('/login');
        $join('hanako');
        $this->assertDatabaseMissing('members', ['login_id' => 'hanako']);
        $link->update(['member_id' => $admin->id]);
        $join('hanako');
        $this->assertDatabaseHas('members', ['login_id' => 'hanako', 'inviter_id' => $admin->id]);
    }

    public function test_with_mail_an_administrator_makes_no_link_where_members_may_not(): void
    {
        config(['openpne.mail_enabled' => true]);
        $this->mode(RegistrationMode::AdminOnly);

        $this->actingAs(Member::factory()->administrator()->create(), 'member')->get('/invite')->assertNotFound();
    }

    public function test_the_first_administrator_needs_no_address(): void
    {
        $this->assertSame(0, Artisan::call('openpne:admin:invite', ['email' => 'Hanako', '--json' => true]));
        $printed = json_decode(Artisan::output(), true);
        $this->assertSame('hanako', $printed['login_id']);
        $url = (string) parse_url($printed['url'], PHP_URL_PATH);

        $form = $this->followingRedirects()->get($printed['url'])->assertOk()->assertInertia(fn (Assert $page) => $page->where('email', 'hanako')->where('loginId', true));
        $token = $form->inertiaProps('token');
        $this->post("/register/{$token}", ['name' => '花子', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect('/member/config/password-help?joined=1');

        $member = Member::where('login_id', 'hanako')->sole();
        $this->assertNull($member->email);
        $this->assertTrue($member->isAdministrator());
        $this->assertTrue(PasswordHelp::hasCode($member));
        $this->get('/admin')->assertOk();
        $this->assertSame(1, Artisan::call('openpne:admin:invite', ['email' => 'hanako']));
    }

    public function test_the_check_says_it_is_meant(): void
    {
        config(['mail.default' => 'log']);
        $check = app(SettingsCheck::class);

        $this->assertSame(['mail_off', Verdict::Ok], [$check->mail()->message, $check->mail()->verdict]);
        $this->assertSame(Verdict::Ok, $check->administratorAddress()->verdict);
        config(['openpne.mail_enabled' => true]);
        $this->assertSame(Verdict::Warn, $check->mail()->verdict);
    }

    public function test_a_member_from_before_is_asked_to_prepare_on_the_first_page(): void
    {
        $member = Member::factory()->create(['email' => 'old@example.com']);
        Member::factory()->create(['email' => null]); // no name to sign in with
        $this->assertSame(1, PasswordHelp::unpreparedMembers());

        $this->actingAs($member, 'member')->get('/')->assertInertia(fn (Assert $page) => $page->where('passwordUnprepared', true));
        $this->get('/member/config')->assertInertia(fn (Assert $page) => $page->where('passwordUnprepared', false));
        PasswordHelp::makeCode($member);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('passwordUnprepared', false));
        $this->assertSame(0, PasswordHelp::unpreparedMembers());
    }

    public function test_the_panel_offers_nothing_that_would_mail(): void
    {
        $this->actingAsAdmin();

        $this->post('/admin/invite-members', ['emails' => 'new@example.com'])->assertStatus(404);
        $this->get('/admin/mail-template-settings')->assertNotFound();
        $this->get('/admin/invite-members')->assertOk()->assertInertia(fn (Assert $page) => $page->where('mail', false));
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_a_member_from_before_is_asked_on_classic_too(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $member = Member::factory()->create();
        $settings = e(route('member.config', ['category' => 'passwordHelp']));

        $this->actingAs($member, 'member')->get('/')->assertOk()->assertSee($settings, false);
        PasswordHelp::makeCode($member);
        $this->get('/')->assertOk()->assertDontSee($settings, false);
    }

    public function test_a_person_who_finds_no_seat_is_told_to_the_administrators_once_until_read(): void
    {
        $this->mode(RegistrationMode::Invite);
        $admin = Member::factory()->administrator()->create();
        Member::factory()->administrator()->create(['is_login_rejected' => true]);
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 2);

        $this->post('/register/capacity-request')->assertRedirect('/login');
        $this->post('/register/capacity-request')->assertRedirect('/login');
        $this->assertDatabaseCount('notifications', 1);
        $admin->unreadNotifications()->update(['read_at' => now()]);
        $this->post('/register/capacity-request');
        $this->assertSame(2, $admin->notifications()->count());

        $this->actingAs($admin, 'member')->get('/notifications')->assertOk();
        $this->post('/notifications/'.$admin->notifications()->firstOrFail()->id.'/open')->assertRedirect('/admin');
    }

    public function test_a_withdrawal_is_told_to_the_administrators(): void
    {
        $admin = Member::factory()->administrator()->create();

        event(new MemberWithdrawn(41, 'Taro', '', 'ja', false));

        $this->assertSame(['member_withdrew', 41, 'Taro'], array_values(Arr::only($admin->notifications()->sole()->data, ['reason', 'member_id', 'name'])));
        $this->actingAs($admin, 'member')->get('/notifications')->assertOk()->assertSee('Taro');
    }

    public function test_the_page_that_would_mail_a_reset_leads_to_the_code(): void
    {
        $this->get('/forgot-password')->assertRedirect('/password-help');
        $email = Member::factory()->create()->email;
        $this->post('/forgot-password', ['email' => $email])->assertRedirect('/password-help')->assertSessionMissing('status');
    }

    public function test_an_address_is_neither_asked_for_nor_taken(): void
    {
        $member = Member::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $this->post('/login', ['email' => $member->email, 'password' => self::PASSWORD]);
        $this->get('/member/config/email')->assertRedirect('/member/config');
        $this->postJson('/member/reauth/email-change', ['current_password' => self::PASSWORD])->assertNotFound();
        $this->assertDatabaseCount('email_change_requests', 0);
    }

    public function test_the_environment_wins_over_settings_kept_from_before(): void
    {
        config(['openpne.mail_enabled' => true, 'mail.default' => 'smtp']);
        $_SERVER[SiteMail::ENV] = 'false';
        try {
            SiteMail::obeyServer();
        } finally {
            unset($_SERVER[SiteMail::ENV]);
        }

        $this->assertFalse(SiteMail::enabled());
        $this->assertSame('array', config('mail.default'));
    }
}
