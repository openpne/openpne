<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\External\Provider;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\RegistrationTokenSource;
use App\Models\AdminRoleInvite;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Models\Profile;
use App\SiteCheck\SettingsCheck;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Concerns\FakesSignInProvider;
use Tests\TestCase;

/** docs/internals/security.md, "Members by signing in". */
class MembersBySigningInTest extends TestCase
{
    use CapturesSecurityLog;
    use FakesSignInProvider;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpProvider();
        Member::factory()->create(['id' => 1]);
        $this->app->setLocale('en');
        $this->withHeader('Accept-Language', 'en');
        config(['openpne.surface_mode' => 'modern_only', 'openpne.sign_in_providers.company.owns_addresses' => true, 'openpne.sign_in_providers.company.registers' => ' Example.com, @example.co.jp ']);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
    }

    /** @param array<string, mixed> $claims */
    private function jiroSignsIn(array $claims = [], string $url = '/login/with/company'): TestResponse
    {
        if ($this->outboundRequests === []) {
            $this->queueMetadata();
        }

        return $this->comeBack($this->leave($this->get($url)), $claims + ['sub' => 'sub-of-jiro', 'email' => 'jiro@example.com', 'name' => ' Jiro ']);
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['open' => ['open'], 'invite' => ['invite'], 'administrators only' => ['admin_only']];
    }

    #[DataProvider('modes')]
    public function test_whoever_signs_in_there_for_the_first_time_is_a_member(string $mode): void
    {
        Notification::fake();
        $this->captureSecurityLog();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, $mode);

        $this->jiroSignsIn()->assertRedirect(route('home'))->assertSessionHas('status', 'Your account is ready.');
        $jiro = Member::where('email', 'jiro@example.com')->sole();
        $this->assertSame(['Jiro', null], [$jiro->name, $jiro->password]);
        $this->assertAuthenticatedAs($jiro, 'member');
        $this->assertSame((int) $jiro->id, ExternalAccount::sole()->member_id);
        $this->assertNotNull(ExternalAccount::sole()->last_used_at);
        $this->assertDatabaseCount('registration_tokens', 0);
        $this->assertOneSecurityEvent('external_sign_in.registered');

        $this->app['auth']->guard('member')->logout();
        $this->jiroSignsIn()->assertRedirect(route('home'));
        $this->assertDatabaseCount('members', 2);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function thoseItDoesNotCover(): array
    {
        return [
            'another domain' => [[], ['email' => 'jiro@example.net']],
            'a domain under it' => [[], ['email' => 'jiro@sub.example.com']],
            'a domain that ends alike' => [[], ['email' => 'jiro@notexample.com']],
            'an address that names it before the last @' => [[], ['email' => '"a@example.com"@example.net']],
            'an address not confirmed' => [[], ['email_verified' => false]],
            'no address' => [[], ['email' => null]],
            'a provider whose addresses are not its own' => [['owns_addresses' => false], []],
            'a setting that is no list of domains' => [['registers' => 'example.com, everyone'], []],
            'no such setting' => [['registers' => null], []],
        ];
    }

    /**
     * @param  array<string, mixed>  $setting
     * @param  array<string, mixed>  $claims
     */
    #[DataProvider('thoseItDoesNotCover')]
    public function test_nobody_else_becomes_one(array $setting, array $claims): void
    {
        config(['openpne.sign_in_providers.company' => array_replace(config('openpne.sign_in_providers.company'), $setting)]);

        $this->jiroSignsIn($claims)->assertRedirect('/login')->assertSessionHas('error');
        $this->assertDatabaseCount('members', 1);
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_a_star_takes_every_address(): void
    {
        config(['openpne.sign_in_providers.company.registers' => '*']);
        $this->jiroSignsIn(['email' => 'jiro@anywhere.example'])->assertRedirect(route('home'));
        $this->assertDatabaseHas('members', ['email' => 'jiro@anywhere.example']);
    }

    public function test_at_google_the_organization_counts(): void
    {
        $google = static function (string $registers): Provider {
            config(['openpne.sign_in_providers.google' => ['client_id' => 'x', 'client_secret' => 'y', 'owns_addresses' => true, 'registers' => $registers]]);

            return Provider::from('google');
        };

        $this->assertTrue($google('example.com')->registers('jiro@example.com', 'example.com'));
        $this->assertTrue($google('example.com')->registers('jiro@alias.example', 'Example.com'));
        $this->assertFalse($google('example.com')->registers('jiro@example.com', null));
        $this->assertFalse($google('example.com')->registers('jiro@example.com', 'other.example'));
        foreach (['*', 'gmail.com', 'example.com,gmail.com'] as $anyone) {
            $this->assertFalse($google($anyone)->registers('jiro@gmail.com', null));
            $this->assertFalse($google($anyone)->registers('jiro@example.com', 'example.com'));
        }
    }

    public function test_a_closed_site_takes_nobody(): void
    {
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');
        $this->jiroSignsIn()->assertRedirect('/login');
        $this->assertDatabaseCount('members', 1);
    }

    public function test_a_full_site_says_so(): void
    {
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 1);
        $this->jiroSignsIn()->assertRedirect('/login')->assertSessionHas('error', 'No more members can join now. Please ask the administrator.');
        $this->assertDatabaseCount('members', 1);
    }

    /** The names go to the site only where they are used. */
    public function test_the_name_is_asked_for_only_where_it_registers(): void
    {
        $this->queueMetadata();
        $this->assertSame('openid email profile', $this->leave($this->get('/login/with/company'))['scope']);
        config(['openpne.sign_in_providers.company.registers' => null]);
        $this->assertSame('openid email', $this->leave($this->get('/login/with/company'))['scope']);
    }

    public function test_what_the_provider_does_not_tell_is_filled_in(): void
    {
        $url = $this->jiroSignsIn(['name' => null])->assertRedirect()->assertSessionMissing('error')->headers->get('Location');
        $this->assertStringContainsString('/register/', (string) $url);
        $this->assertDatabaseCount('members', 1);
        // Another tab goes on with it.
        $this->jiroSignsIn(['name' => null])->assertRedirect((string) $url);

        $this->get((string) $url)->assertInertia(fn (Assert $page) => $page->component('auth/register-complete')->where('email', 'jiro@example.com')->where('external.account.name', 'Example')->where('external.nickname', ''));
        $this->post((string) $url, ['name' => 'Jiro', 'with_account' => true])->assertSessionHasNoErrors()->assertRedirect(route('home'));
        $this->assertNull(Member::where('email', 'jiro@example.com')->sole()->password);
    }

    public function test_a_profile_item_that_may_stay_empty_holds_nobody_up_and_one_that_may_not_does(): void
    {
        $item = Profile::factory()->create(['form_type' => 'input', 'value_type' => 'string', 'is_disp_regist' => true, 'is_required' => false, 'is_edit_public_flag' => true]);
        $this->jiroSignsIn()->assertRedirect(route('home'));

        $this->app['auth']->guard('member')->logout();
        $item->update(['is_required' => true]);
        $url = $this->jiroSignsIn(['sub' => 'sub-of-saburo', 'email' => 'saburo@example.com', 'name' => 'Saburo'])->assertRedirect()->headers->get('Location');
        $this->get((string) $url)->assertInertia(fn (Assert $page) => $page->component('auth/register-complete')->where('external.nickname', 'Saburo'));
        $this->assertDatabaseMissing('members', ['email' => 'saburo@example.com']);
    }

    public function test_an_invitation_is_kept_with_who_sent_it(): void
    {
        app(IssueRegistrationToken::class)('jiro@example.com', RegistrationTokenSource::MemberInvite, Member::find(1));
        $this->jiroSignsIn()->assertRedirect(route('home'));
        $jiro = Member::where('email', 'jiro@example.com')->sole();
        $this->assertSame(1, (int) $jiro->inviter_id);
        $this->assertTrue($jiro->friendships()->whereKey(1)->exists());
    }

    public function test_an_invitation_the_mode_has_stopped_is_not_in_the_way(): void
    {
        app(IssueRegistrationToken::class)('jiro@example.com', RegistrationTokenSource::MemberInvite, Member::find(1));
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'admin_only');
        $this->jiroSignsIn()->assertRedirect(route('home'));
        $this->assertNull(Member::where('email', 'jiro@example.com')->sole()->inviter_id);
    }

    public function test_a_form_left_open_is_not_gone_back_to_once_the_mode_stopped_it(): void
    {
        app(IssueRegistrationToken::class)('jiro@example.com', RegistrationTokenSource::MemberInvite, Member::find(1));
        $this->jiroSignsIn(['name' => null])->assertRedirect();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'admin_only');
        $this->jiroSignsIn()->assertRedirect(route('home'));
        $this->assertDatabaseHas('members', ['email' => 'jiro@example.com']);
    }

    /** @return array<string, array{string}> */
    public static function blankNames(): array
    {
        return ['a full-width space' => ["\u{3000}"], 'control characters' => ["\t\u{7}\n"]];
    }

    #[DataProvider('blankNames')]
    public function test_a_name_the_form_would_refuse_is_asked_for(string $name): void
    {
        $this->assertStringContainsString('/register/', (string) $this->jiroSignsIn(['name' => $name])->headers->get('Location'));
        $this->assertDatabaseCount('members', 1);
    }

    public function test_an_administrator_who_was_invited_becomes_one(): void
    {
        AdminRoleInvite::create(['email' => 'jiro@example.com', 'expires_at' => now()->addDay()->getTimestamp(), 'created_at' => now()]);
        app(IssueRegistrationToken::class)->unmailedLink('jiro@example.com', RegistrationTokenSource::AdminRoleInvite);
        $this->jiroSignsIn()->assertRedirect(url('/admin'));
        $this->assertTrue(Member::where('email', 'jiro@example.com')->sole()->isAdministrator());
    }

    public function test_a_member_with_the_address_is_connected_and_not_doubled(): void
    {
        $jiro = Member::factory()->create(['email' => 'Jiro@Example.com']);
        $this->jiroSignsIn()->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($jiro, 'member');
        $this->assertDatabaseCount('members', 2);
    }

    public function test_one_whose_login_was_stopped_does_not_come_back_as_another(): void
    {
        Member::factory()->create(['email' => 'jiro@example.com', 'is_login_rejected' => true]);
        $this->jiroSignsIn()->assertRedirect('/login')->assertSessionHas('error', 'You cannot sign in now. Please ask the administrator.');
        $this->assertDatabaseCount('members', 2);
    }

    public function test_the_check_says_whom_it_registers_or_why_nobody(): void
    {
        $message = static fn (): string => implode(',', array_column(app(SettingsCheck::class)->registeringProviders(), 'message'));
        $first = Member::find(1);
        $first?->forceFill(['email' => null, 'login_id' => 'first'])->save();
        $this->assertSame('sign_in_registers_unknown', $message());
        $first?->forceFill(['email' => 'First@Example.CO.JP'])->save();
        $this->assertSame('sign_in_registers', $message());
        $first?->forceFill(['email' => 'first@sub.example.com'])->save();
        $this->assertSame('sign_in_registers_unknown', $message());
        $this->connected('sub-of-first', $first);
        $this->assertSame('sign_in_registers', $message());
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');
        $this->assertSame('sign_in_registers_closed', $message());
        config(['openpne.sign_in_providers.company.owns_addresses' => false]);
        $this->assertSame('sign_in_registers_owns', $message());
        config(['openpne.sign_in_providers.company.owns_addresses' => true, 'openpne.sign_in_providers.company.registers' => 'everyone']);
        $this->assertSame('sign_in_registers_domain', $message());
        config(['openpne.sign_in_providers' => ['google' => ['client_id' => 'x', 'client_secret' => 'y', 'owns_addresses' => true, 'registers' => 'gmail.com']]]);
        $this->assertSame('sign_in_registers_anyone', $message());
        config(['openpne.sign_in_providers.google.registers' => null]);
        $this->assertSame('', $message());
    }
}
