<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\MemberSessions;
use App\Auth\SessionGuard;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PasswordHelpTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sufficiently-long-pw';

    private const NEW = 'another-long-secret';

    private Member $parent;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::CaptchaEnabled, false);
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, true);
        Member::factory()->create(['id' => 1]);
        $this->parent = Member::factory()->create(['name' => 'Hanako', 'password' => Hash::make(self::PASSWORD)]);
    }

    public function test_a_link_registers_a_person_with_a_login_id_and_the_makers_help(): void
    {
        $link = $this->link();
        $this->guest()->get($link->url())->assertOk()->assertSee('Hanako');

        $this->join($link)->assertRedirect(route('member.config.password-help', ['joined' => 1]));

        $child = $this->child();
        $this->assertNull($child->email);
        $this->assertSame($this->parent->id, $child->inviter_id);
        $this->assertTrue(PasswordHelp::helps($this->parent->id, $child));
        $this->assertDatabaseHas('friendships', ['member_id' => $child->id, 'friend_id' => $this->parent->id]);
        $this->assertDatabaseHas('password_codes', ['member_id' => $child->id]);

        // One person: the next one is turned away.
        $this->guest();
        $this->join($link, 'other');
        $this->assertDatabaseMissing('members', ['login_id' => 'other']);
        $this->login('TARO')->assertRedirect('/');
        $this->assertAuthenticatedAs($child, 'member');
    }

    public function test_help_can_be_declined_and_is_not_given_by_a_link_for_several(): void
    {
        $this->join($this->link(), 'taro', ['takes_help' => false]);
        $this->join($this->link(maxUses: 10), 'jiro');

        $this->assertDatabaseCount('members', 4);
        $this->assertDatabaseCount('password_helpers', 0);
    }

    public function test_the_link_follows_the_setting_and_the_registration_mode(): void
    {
        $link = $this->link();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'admin_only');
        $this->guest();
        $this->join($link);
        $this->assertDatabaseMissing('members', ['login_id' => 'taro']);

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, false);
        $this->actingAs($this->parent)->post('/invite/links', ['without_email' => true, 'days' => 1, 'max_uses' => 1])->assertForbidden();
        $this->guest();
        $this->join($link);
        $this->assertDatabaseMissing('members', ['login_id' => 'taro']);
    }

    public function test_a_login_id_never_looks_like_an_address_and_is_one_members(): void
    {
        $link = $this->link(maxUses: 10);
        foreach (['ab', 'taro@example.com', '1taro', 'たろう', 'ta ro'] as $bad) {
            $this->join($link, $bad)->assertSessionHasErrors('login_id');
        }
        $this->join($link, 'taro');
        $this->guest();
        $this->join($link, 'Taro')->assertSessionHasErrors('login_id');
    }

    public function test_the_code_sets_a_password_once_and_is_replaced(): void
    {
        $child = $this->registered();
        $code = PasswordHelp::makeCode($child);

        $this->useCode('taro', 'ZZZZ-ZZZZ-ZZZZ-ZZZZ')->assertSessionHasErrors('code');
        $this->useCode('nobody', $code)->assertSessionHasErrors('code');
        $this->useCode('taro', strtolower(str_replace('-', ' ', $code)))->assertRedirect(route('password_help.done'));
        $this->assertTrue(Hash::check(self::NEW, $child->fresh()->password));
        $this->useCode('taro', $code)->assertSessionHasErrors('code');
        $this->assertDatabaseHas('password_codes', ['member_id' => $child->id]);
    }

    public function test_a_member_a_mail_reaches_has_neither_way(): void
    {
        $code = PasswordHelp::makeCode($this->parent);
        $this->useCode($this->parent->email, $code)->assertSessionHasErrors('code');

        config(['openpne.mail_enabled' => false]);
        $this->useCode($this->parent->email, $code)->assertRedirect(route('password_help.done'));
    }

    public function test_the_helper_lets_the_person_set_a_password_at_once_when_no_device_is_signed_in(): void
    {
        $child = $this->registered();
        $url = $this->ask('taro');
        $this->guest()->get($url)->assertOk();
        $this->post($url, $this->newPassword());
        $this->assertFalse(Hash::check(self::NEW, $child->fresh()->password), 'nothing is set before the helper confirms');

        $this->give($child, $this->digits() === '000000' ? '000001' : '000000')->assertSessionHasErrors('digits');
        $this->give($child)->assertSessionHasNoErrors();

        $this->guest()->post($url, $this->newPassword())->assertRedirect(route('login'));
        $this->assertTrue(Hash::check(self::NEW, $child->fresh()->password));
        $this->post($url, ['password' => 'third-long-secret', 'password_confirmation' => 'third-long-secret']);
        $this->assertTrue(Hash::check(self::NEW, $child->fresh()->password), 'it works once');
    }

    public function test_a_signed_in_device_has_a_day_to_stop_it(): void
    {
        $child = $this->registered();
        $this->signedIn($child);
        $url = $this->ask('taro');
        $this->give($child);

        $this->guest()->post($url, $this->newPassword());
        $this->assertFalse(Hash::check(self::NEW, $child->fresh()->password));

        $this->answer('stop');
        $this->assertSame('stopped', PasswordHelpRequest::sole()->state());
        $this->travel(25)->hours();
        $this->guest()->post($url, $this->newPassword());
        $this->assertFalse(Hash::check(self::NEW, $child->fresh()->password));
    }

    public function test_a_signed_in_device_can_let_it_through_and_a_day_does_too(): void
    {
        $child = $this->registered();
        foreach (['mine', null] as $answer) {
            $this->signedIn($child->fresh());
            $child->forceFill(['password' => Hash::make(self::PASSWORD)])->save();
            $url = $this->ask('taro');
            $this->give($child);
            $answer === null
                ? $this->travel(25)->hours()
                : $this->answer($answer);
            $this->guest()->post($url, $this->newPassword())->assertRedirect(route('login'));
            $this->assertTrue(Hash::check(self::NEW, $child->fresh()->password));
        }
    }

    public function test_a_removed_or_banned_helper_and_anyone_else_give_nothing(): void
    {
        $child = $this->registered();
        $stranger = Member::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $url = $this->ask('taro');
        $this->give($child, by: $stranger)->assertSessionHasErrors('digits');

        $this->give($child);
        PasswordHelper::query()->delete();
        $this->guest()->post($url, $this->newPassword());
        $this->assertFalse(Hash::check(self::NEW, $child->fresh()->password), 'removed after confirming');
    }

    public function test_a_helper_who_did_it_for_themselves_is_put_out_by_the_members_own_code(): void
    {
        $child = $this->registered();
        $code = PasswordHelp::makeCode($child);
        $url = $this->ask('taro');
        $this->give($child);
        $this->guest()->post($url, $this->newPassword());

        // Signed in as the member, they can add no way in of their own.
        $this->guest();
        $this->login('taro', self::NEW);
        foreach (['email-change', 'password-help-setup', 'withdrawal'] as $purpose) {
            $this->postJson("/member/reauth/{$purpose}", ['current_password' => self::NEW])->assertNotFound();
        }

        $this->guest();
        $this->post('/password-help/code', ['login' => 'taro', 'code' => $code, 'password' => 'third-long-secret', 'password_confirmation' => 'third-long-secret'])
            ->assertRedirect(route('password_help.done'));
        $this->assertTrue(Hash::check('third-long-secret', $child->fresh()->password));
        $this->assertNull(PasswordHelp::hold($child->fresh()));
    }

    public function test_an_unknown_name_gets_the_same_page(): void
    {
        $url = $this->ask('nobody');
        $this->guest()->get($url)->assertOk()->assertSee('asking');
        $this->assertNull(PasswordHelpRequest::sole()->member_id);
    }

    public function test_a_reset_keeps_the_second_factor(): void
    {
        $child = $this->registered();
        $child->passkeys()->create(['name' => '', 'credential_id' => 'x', 'credential' => []]);
        $this->useCode('taro', PasswordHelp::makeCode($child));
        $this->guest();
        $this->login('taro', self::NEW)->assertRedirect(route('login.passkey'));
        $this->assertGuest('member');
    }

    public function test_the_operators_page_sets_a_password(): void
    {
        $child = $this->registered();
        $this->artisan('openpne:member:password-page', ['member' => 'taro'])->expectsOutputToContain('/password-help/')->assertSuccessful();
        $this->artisan('openpne:member:password-page', ['member' => $this->parent->id])->assertFailed();
        $this->guest()->post('/password-help/'.PasswordHelp::openByOperator($child), $this->newPassword())->assertRedirect(route('login'));
        $this->assertTrue(Hash::check(self::NEW, $child->fresh()->password));
        $this->assertNull(PasswordHelp::hold($child->fresh()));
    }

    private function link(int $maxUses = 1): InviteLink
    {
        $this->guest();
        $this->login($this->parent->email);
        $this->post('/invite/links', ['without_email' => true, 'days' => 1, 'max_uses' => $maxUses, 'offers_help' => true])->assertSessionHasNoErrors();

        return InviteLink::latest('id')->firstOrFail();
    }

    /** @param  array<string, mixed>  $with */
    private function join(InviteLink $link, string $loginId = 'taro', array $with = []): TestResponse
    {
        return $this->guest()->post("/invite/{$link->token}/join", $with + ['name' => 'Little one', 'login_id' => $loginId, 'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD, 'takes_help' => true]);
    }

    private function registered(): Member
    {
        $this->join($this->link());
        DB::table('sessions')->delete();

        return $this->child();
    }

    private function child(): Member
    {
        return Member::where('login_id', 'taro')->firstOrFail();
    }

    /** A row as the member's browser leaves it: the test client keeps no second browser. */
    private function signedIn(Member $member): void
    {
        $guard = Auth::guard('member');
        assert($guard instanceof SessionGuard);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $member->id, 'last_activity' => now()->getTimestamp(),
            'payload' => base64_encode((string) json_encode([$guard->getName() => $member->id, $guard->generationKey() => (int) $member->session_generation, $guard->signedInAtKey() => now()->getTimestamp()]))]);
        $this->assertCount(1, MemberSessions::of($member));
    }

    private function ask(string $login): string
    {
        return (string) $this->guest()->post('/password-help/ask', ['login' => $login])->headers->get('Location');
    }

    private function digits(): string
    {
        return PasswordHelpRequest::latest('id')->firstOrFail()->digits;
    }

    private function give(Member $child, ?string $digits = null, ?Member $by = null): TestResponse
    {
        $by ??= $this->parent;
        $this->guest();
        $this->post('/login', ['email' => $by->email, 'password' => self::PASSWORD]);
        $grant = $this->postJson('/member/reauth/password-help-give', ['current_password' => self::PASSWORD])->assertCreated()->json('grant');

        return $this->post('/member/config/password-help/give', ['member_id' => $child->id, 'digits' => $digits ?? $this->digits(), 'reauth_grant' => $grant]);
    }

    private function answer(string $answer): void
    {
        $this->guest()->login('taro');
        $this->post('/member/config/password-help/requests/'.PasswordHelpRequest::latest('id')->firstOrFail()->id, ['answer' => $answer]);
    }

    private function useCode(string $login, string $code): TestResponse
    {
        return $this->guest()->post('/password-help/code', ['login' => $login, 'code' => $code] + $this->newPassword());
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
