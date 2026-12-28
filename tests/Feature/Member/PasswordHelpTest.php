<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Features\Auth\Actions\RegisterWithoutEmail;
use App\Features\Auth\Events\MemberRegistered;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\AdminRoleInvite;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\PasswordPage;
use App\Models\RegistrationToken;
use App\Support\Housekeeping;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** docs/internals/security.md, "Registering without an address" and "A forgotten password without mail". */
class PasswordHelpTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sufficiently-long-pw';

    private const NEW = 'another-long-secret';

    private const CODE = '/[0-9A-HJKMNP-TV-Z]{4}(?:-[0-9A-HJKMNP-TV-Z]{4}){3}/';

    private Member $maker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::CaptchaEnabled, false);
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, true);
        Member::factory()->create(['id' => 1]);
        $this->maker = Member::factory()->create(['name' => 'Hanako', 'password' => Hash::make(self::PASSWORD)]);
    }

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['classic' => ['classic'], 'modern' => ['modern']];
    }

    private function useSurface(string $surface): void
    {
        config(['openpne.surface_mode' => $surface.'_only']);
    }

    #[DataProvider('surfaces')]
    public function test_a_link_registers_a_person_with_a_login_id_and_shows_the_code_once(string $surface): void
    {
        $this->useSurface($surface);
        $link = $this->link();
        $this->guest()->get($link->url())->assertOk()->assertSee('Hanako');

        $page = $this->join($link)->assertRedirect(self::settings($surface, joined: true));
        $shown = $this->get($page->headers->get('Location'))->assertOk();
        $code = $this->codeOn($shown);
        $this->assertDoesNotMatchRegularExpression(self::CODE, (string) $this->get(self::settings($surface))->assertOk()->getContent());

        $new = $this->taro();
        $this->assertNull($new->email);
        $this->assertSame($this->maker->id, $new->inviter_id);
        $this->assertDatabaseHas('friendships', ['member_id' => $new->id, 'friend_id' => $this->maker->id]);

        // One person: the next one is turned away.
        $this->join($link, 'other');
        $this->assertDatabaseMissing('members', ['login_id' => 'other']);

        $this->useCode('taro', $code)->assertRedirect(route('password_help.done'));
        $this->assertNotSame($code, $this->codeOn($this->get(route('password_help.done'))->assertOk()));
        $this->login('TARO', self::NEW)->assertRedirect('/');
        $this->assertAuthenticatedAs($new, 'member');
    }

    #[DataProvider('surfaces')]
    public function test_a_registration_that_is_refused_says_why_on_the_page_of_the_link(string $surface): void
    {
        $this->useSurface($surface);
        $link = $this->link(maxUses: 10);
        foreach (['ab', 'taro@example.com', '1taro', 'たろう', 'ta ro'] as $bad) {
            $this->join($link, $bad)->assertRedirect($link->url())->assertSessionHasErrors('login_id');
        }
        $this->join($link)->assertSessionHasNoErrors();
        $this->join($link, 'Taro')->assertSessionHasErrors('login_id');
        $this->assertDatabaseCount('members', 3);
    }

    public function test_full_width_letters_are_taken_as_the_ones_they_stand_for(): void
    {
        $this->join($this->link(), 'Ｔａｒｏ')->assertSessionHasNoErrors();
        $this->taro();

        $this->guest()->login('ＴＡＲＯ')->assertSessionHasNoErrors();
        $this->assertAuthenticated('member');
    }

    public function test_a_login_id_is_not_one_that_leads_elsewhere(): void
    {
        $link = $this->link(maxUses: 10);
        DB::table('members')->where('id', Member::factory()->create()->id)->update(['email' => 'imported']);
        AdminRoleInvite::insert(['email' => 'chief', 'expires_at' => now()->addDay()->getTimestamp(), 'created_at' => now()]);

        $this->join($link, 'imported')->assertSessionHasErrors('login_id');
        $this->join($link, 'chief')->assertSessionHasErrors('login_id');
    }

    public function test_an_address_without_an_at_sign_still_signs_in(): void
    {
        $member = Member::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        DB::table('members')->where('id', $member->id)->update(['email' => 'imported']);

        $this->guest()->login('imported');
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_a_link_for_several_makes_no_friends(): void
    {
        $this->join($this->link(maxUses: 10));

        $this->assertDatabaseCount('friendships', 0);
    }

    public function test_the_link_follows_the_setting_and_the_registration_mode(): void
    {
        $link = $this->link();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'admin_only');
        $this->join($link);
        $this->assertDatabaseMissing('members', ['login_id' => 'taro']);

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, false);
        $this->actingAs($this->maker)->post('/invite/links', ['without_email' => true, 'days' => 1, 'max_uses' => 1])->assertForbidden();
        $this->join($link);
        $this->assertDatabaseMissing('members', ['login_id' => 'taro']);
    }

    public function test_the_seat_of_an_invited_person_is_not_taken(): void
    {
        $link = $this->link();
        RegistrationToken::create(['email' => 'invited@example.com', 'token' => hash('sha256', 'x'), 'created_at' => now()]);
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 3);

        $this->join($link);
        $this->assertDatabaseMissing('members', ['login_id' => 'taro']);

        $this->setSnsSetting(SnsSettingKey::MemberCapacity, 4);
        $this->join($link);
        $this->taro();
    }

    public function test_a_listener_that_fails_keeps_nobody_from_their_code(): void
    {
        $link = $this->link();
        Event::listen(MemberRegistered::class, fn () => throw new RuntimeException('no room'));

        [$member, $code] = app(RegisterWithoutEmail::class)($link, ['name' => 'Taro', 'login_id' => 'taro', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);

        $this->assertTrue($member->is($this->taro()));
        $this->assertMatchesRegularExpression(self::CODE, $code);
    }

    #[DataProvider('surfaces')]
    public function test_the_code_works_once_and_is_replaced(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->registered();
        $code = PasswordHelp::makeCode($member);
        $this->guest()->get('/password-help')->assertOk();

        $this->useCode('taro', 'ZZZZ-ZZZZ-ZZZZ-ZZZZ')->assertRedirect(route('password_help'))->assertSessionHasErrors('code');
        $this->useCode('nobody', $code)->assertRedirect(route('password_help'))->assertSessionHasErrors('code');
        $this->useCode('taro', "\xff")->assertSessionHasErrors('code');
        $this->useCode('taro', $code, 'short')->assertRedirect(route('password_help'))->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check(self::PASSWORD, $member->fresh()->password));

        $this->useCode('taro', strtolower(str_replace('-', ' ', $code)))->assertRedirect(route('password_help.done'));
        $this->assertTrue(Hash::check(self::NEW, $member->fresh()->password));
        $this->assertSame('password_changed', $member->notifications()->sole()->data['reason'] ?? null);
        $this->useCode('taro', $code)->assertSessionHasErrors('code');
        $this->assertDatabaseHas('password_codes', ['member_id' => $member->id]);
    }

    public function test_a_code_goes_on_working_after_an_address_is_added(): void
    {
        $member = $this->registered();
        $code = PasswordHelp::makeCode($member);
        $member->forceFill(['email' => 'taro@example.com'])->save();

        $this->assertTrue(PasswordHelp::offeredTo($member));
        $this->useCode('taro@example.com', $code)->assertRedirect(route('password_help.done'));
    }

    #[DataProvider('surfaces')]
    public function test_a_new_code_is_made_in_the_settings_after_a_check(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->registered();
        $old = PasswordHelp::makeCode($member);
        $this->guest()->login('taro');

        $this->post('/member/config/password-help/code', ['current_password' => 'wrong'])->assertSessionHasErrors();
        $made = $this->post('/member/config/password-help/code', ['current_password' => self::PASSWORD])->assertRedirect(self::settings($surface));
        $code = $this->codeOn($this->get($made->headers->get('Location')));

        $this->assertNotSame($old, $code);
        $this->assertContains('code_made', $member->notifications()->get()->pluck('data.reason'));
        $this->useCode('taro', $old)->assertSessionHasErrors('code');
        $this->useCode('taro', $code)->assertRedirect(route('password_help.done'));
    }

    #[DataProvider('surfaces')]
    public function test_a_changed_password_ends_the_code_and_leads_to_a_new_one(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->registered();
        $code = PasswordHelp::makeCode($member); // by someone else who knew the password
        $this->actingAs($member, 'member');
        $grant = $this->grantFor($member, ReauthPurpose::PasswordChange);
        $surface === 'classic'
            ? $this->get('/member/config?category=password')->assertSee('any password reset code you have stops working')
            : $this->get('/member/config/password')->assertInertia(fn (Assert $page) => $page->where('endsPrepared', true));

        $this->post('/member/config/password', $this->newPassword() + ['reauth_grant' => $grant])
            ->assertRedirect(self::settings($surface))->assertSessionHas('status');
        $this->assertTrue(PasswordHelp::unprepared($member));
        $this->useCode('taro', $code, 'third-long-secret')->assertSessionHasErrors('code');
        $this->assertTrue(Hash::check(self::NEW, $member->fresh()->password));
    }

    public function test_the_operators_page_ends_the_code(): void
    {
        $member = $this->registered();
        $code = PasswordHelp::makeCode($member);
        $this->post($this->guestUrl('taro'), $this->newPassword())->assertRedirect(route('login'));

        $this->useCode('taro', $code, 'third-long-secret')->assertSessionHasErrors('code');
        $this->assertTrue(Hash::check(self::NEW, $member->fresh()->password));
        $this->assertTrue(PasswordHelp::unprepared($member));
    }

    #[DataProvider('surfaces')]
    public function test_one_who_is_signed_in_is_told_to_log_out_first(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->registered();
        $url = $this->guestUrl('taro');
        $this->login((string) $this->maker->email);

        foreach (['/password-help', $url] as $page) {
            $this->get($page)->assertRedirect(route('home'))->assertSessionHas('status');
        }
        $this->post($url, $this->newPassword())->assertRedirect(route('home'));
        $this->post('/password-help/code', ['login' => 'taro', 'code' => 'x'] + $this->newPassword())->assertRedirect(route('home'));
        $this->assertTrue(Hash::check(self::PASSWORD, $member->fresh()->password));
    }

    public function test_one_login_id_has_one_count_of_tries_however_it_is_written(): void
    {
        $this->registered();
        for ($i = 0; $i < 20; $i++) {
            $this->travel(1)->minutes();
            $this->useCode($i % 2 === 0 ? 'taro' : 'ＴＡＲＯ', 'ZZZZ-ZZZZ-ZZZZ-ZZZZ')->assertSessionHasErrors('code');
        }
        $this->useCode('Taro', 'ZZZZ-ZZZZ-ZZZZ-ZZZZ')->assertTooManyRequests();
        $this->useCode('jiro', 'ZZZZ-ZZZZ-ZZZZ-ZZZZ')->assertSessionHasErrors('code');
    }

    public function test_operators_pages_do_not_use_up_one_anothers_tries(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->travel(1)->minutes();
            $this->guest()->post('/password-help/'.str_repeat('x', 40), $this->newPassword())->assertRedirect();
        }
        $this->registered();
        $this->post($this->guestUrl('taro'), $this->newPassword())->assertRedirect(route('login'));
    }

    #[DataProvider('surfaces')]
    public function test_a_member_a_mail_reaches_is_offered_no_code(string $surface): void
    {
        $this->useSurface($surface);
        $this->guest()->login((string) $this->maker->email);

        $this->post('/member/config/password-help/code', ['current_password' => self::PASSWORD])->assertForbidden();
        $this->assertDatabaseCount('password_codes', 0);
    }

    public function test_a_reset_keeps_the_second_factor(): void
    {
        $member = $this->registered();
        $member->passkeys()->create(['name' => '', 'credential_id' => 'x', 'credential' => []]);

        $this->useCode('taro', PasswordHelp::makeCode($member));
        $this->guest()->login('taro', self::NEW)->assertRedirect(route('login.passkey'));
        $this->assertGuest('member');
    }

    #[DataProvider('surfaces')]
    public function test_the_operators_page_sets_a_password_once(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->registered();
        $url = $this->printed('taro');
        $newer = $this->printed((string) $member->id);
        $this->assertDatabaseHas('admin_operations', ['operation' => 'member.password_page_printed', 'member_id' => $member->id]);

        $this->guest()->get($url)->assertOk()->assertDontSee('taro');
        $this->post($url, $this->newPassword())->assertRedirect($url);
        $this->get($newer)->assertOk()->assertSee('taro');
        $this->post($newer, ['password' => 'short', 'password_confirmation' => 'short'])->assertRedirect($newer)->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check(self::PASSWORD, $member->fresh()->password));

        $this->post($newer, $this->newPassword())->assertRedirect(route('login'));
        $this->assertTrue(Hash::check(self::NEW, $member->fresh()->password));
        $this->post($newer, ['password' => 'third-long-secret', 'password_confirmation' => 'third-long-secret'])->assertRedirect($newer);
        $this->assertTrue(Hash::check(self::NEW, $member->fresh()->password));
    }

    public function test_the_operators_page_is_for_a_member_with_an_address_too(): void
    {
        $this->post($this->guestUrl((string) $this->maker->email), $this->newPassword())->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::NEW, $this->maker->fresh()->password));
    }

    public function test_the_operators_page_ends_with_its_day_and_with_a_changed_password(): void
    {
        $member = $this->registered();
        $url = $this->guestUrl('taro');
        $this->travel(PasswordPage::HOURS)->hours();
        $this->post($url, $this->newPassword())->assertRedirect($url);
        $this->assertTrue(Hash::check(self::PASSWORD, $member->fresh()->password));
        app(Housekeeping::class)->run();
        $this->assertDatabaseCount('password_pages', 0);

        $url = $this->guestUrl('taro');
        $this->useCode('taro', PasswordHelp::makeCode($member));
        $this->guest()->post($url, ['password' => 'third-long-secret', 'password_confirmation' => 'third-long-secret'])->assertRedirect($url);
        $this->assertTrue(Hash::check(self::NEW, $member->fresh()->password));
    }

    public function test_no_page_is_printed_for_one_who_could_not_use_it(): void
    {
        $refused = [
            'an AI account' => Member::factory()->aiAccount($this->maker)->create(),
            'one who is leaving' => Member::factory()->create(['withdrawal_started_at' => now()]),
            'one with no name to sign in with' => Member::factory()->create(['email' => null]),
        ];
        foreach ($refused as $why => $member) {
            $this->assertSame(1, $this->withoutMockingConsoleOutput()->artisan('openpne:member:password-page', ['member' => (string) $member->id]), $why);
        }
        $this->assertDatabaseCount('password_pages', 0);
    }

    private static function settings(string $surface, bool $joined = false): string
    {
        return $surface === 'classic'
            ? '/member/config?category=passwordHelp'.($joined ? '&joined=1' : '')
            : '/member/config/password-help'.($joined ? '?joined=1' : '');
    }

    private function codeOn(TestResponse $page): string
    {
        $this->assertSame(1, preg_match(self::CODE, (string) $page->getContent(), $found), 'no code on the page');

        return $found[0];
    }

    private function printed(string $member): string
    {
        $this->withoutMockingConsoleOutput()->artisan('openpne:member:password-page', ['member' => $member]);
        $this->assertSame(1, preg_match('#https?://\S+/password-help/\w+#', Artisan::output(), $url));

        return $url[0];
    }

    private function guestUrl(string $member): string
    {
        $url = $this->printed($member);
        $this->guest();

        return $url;
    }

    private function link(int $maxUses = 1): InviteLink
    {
        $this->guest()->login((string) $this->maker->email);
        $this->post('/invite/links', ['without_email' => true, 'days' => 1, 'max_uses' => $maxUses])->assertSessionHasNoErrors();

        return InviteLink::latest('id')->firstOrFail();
    }

    private function join(InviteLink $link, string $loginId = 'taro'): TestResponse
    {
        return $this->guest()->post("/invite/{$link->token}/join", ['name' => 'Taro', 'login_id' => $loginId, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
    }

    private function registered(): Member
    {
        return Member::factory()->create(['email' => null, 'login_id' => 'taro', 'password' => Hash::make(self::PASSWORD)]);
    }

    private function taro(): Member
    {
        return Member::where('login_id', 'taro')->sole();
    }

    private function useCode(string $login, string $code, string $password = self::NEW): TestResponse
    {
        return $this->guest()->post('/password-help/code', ['login' => $login, 'code' => $code, 'password' => $password, 'password_confirmation' => $password]);
    }

    /** @return array<string, string> */
    private function newPassword(): array
    {
        return ['password' => self::NEW, 'password_confirmation' => self::NEW];
    }

    private function login(string $name, string $password = self::PASSWORD): TestResponse
    {
        return $this->post('/login', ['email' => $name, 'password' => $password]);
    }

    private function guest(): static
    {
        Auth::guard('member')->logout();
        $this->flushSession();
        Auth::forgetGuards();

        return $this;
    }
}
