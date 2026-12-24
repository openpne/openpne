<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthPurpose;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Models\ReauthEnding;
use App\Models\ReauthGrant;
use App\Notifications\Member\EmailChangeConfirmationNotification;
use App\Support\Housekeeping;
use Closure;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

class ReauthGrantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    /** @param  array<string, string>  $proof */
    private function confirm(array $proof = ['current_password' => 'password']): TestResponse
    {
        return $this->postJson('/member/reauth/email-change', $proof);
    }

    private function save(?string $grant, string $email = 'new@example.com'): TestResponse
    {
        return $this->post('/member/config/email', ['reauth_grant' => $grant, 'new_email' => $email]);
    }

    private function issued(): string
    {
        return (string) $this->confirm()->assertCreated()->json('grant');
    }

    private function withTotp(Member $member): Member
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function otp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->fresh()->two_factor_secret));
    }

    private function assertAskedAgain(TestResponse $response): void
    {
        $response->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']));
        $this->assertSame(0, EmailChangeRequest::count());
    }

    public function test_the_identity_check_issues_a_grant_that_one_save_spends(): void
    {
        $this->freezeSecond();
        $member = Member::factory()->create();
        $this->logInMember($member);

        $response = $this->confirm()->assertCreated();
        $this->assertSame(ReauthPurpose::EmailChange->grantSeconds(), $response->json('expiresIn'));
        $grant = (string) $response->json('grant');

        $this->save($grant)->assertRedirect(route('member.config', ['category' => 'email']));
        $this->assertDatabaseHas('email_change_requests', ['member_id' => $member->getKey(), 'new_email' => 'new@example.com']);
        $this->assertNotNull(ReauthGrant::find($grant)?->used_at);

        $token = EmailChangeRequest::value('token');

        // A resend after the answer was lost: answered as the success it was, writing nothing more.
        $this->save($grant, ' NEW@example.com ')
            ->assertRedirect(route('member.config', ['category' => 'email']))->assertSessionHas('status');
        $this->assertSame($token, EmailChangeRequest::value('token'));

        // Another address on the used grant is a second change, not a resend: it asks again.
        $this->save($grant, 'other@example.com')
            ->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']))->assertSessionMissing('status');
        $this->assertSame(['new@example.com'], EmailChangeRequest::pluck('new_email')->all());
        $this->assertSame($token, EmailChangeRequest::value('token'));
        Notification::assertSentOnDemandTimes(EmailChangeConfirmationNotification::class, 1);

        // Once the link it sent has lapsed, there is no success left to repeat.
        EmailChangeRequest::query()->update(['created_at' => now()->subMinutes((int) config('openpne.email_change.token_ttl_minutes') + 1)]);
        $this->save($grant, 'new@example.com')
            ->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']))->assertSessionMissing('status');
    }

    public function test_a_guard_without_an_absolute_lifetime_still_issues_grants(): void
    {
        config(['auth.guards.member.absolute_lifetime' => false]);
        Auth::forgetGuards();
        $member = Member::factory()->create();
        $this->logInMember($member);

        $this->confirm()->assertCreated();
    }

    public function test_a_wrong_proof_issues_nothing_and_a_save_without_a_grant_asks_again(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);

        $this->confirm(['current_password' => 'wrong-password'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame(0, ReauthGrant::count());

        $this->assertAskedAgain($this->save(null));
        $this->withHeader('X-Inertia', 'true')->save('x')->assertSessionHasErrors(['reauth' => __('Some time has passed, so please confirm it is you again.')]);
    }

    public function test_a_modern_save_asked_again_returns_to_its_form_only_on_this_site(): void
    {
        $this->logInMember(Member::factory()->create());
        $this->withHeader('X-Inertia', 'true');

        session()->setPreviousUrl(url('/member/config'));
        $this->withHeader('Referer', url('/member/config/email'))->post('/member/config/email', ['reauth_grant' => 'x', 'new_email' => 'new@example.com'])
            ->assertRedirect('/member/config/email');
        $this->withHeader('Referer', 'https://elsewhere.example/page')->post('/member/config/email', ['reauth_grant' => 'x', 'new_email' => 'new@example.com'])
            ->assertRedirect('/member/config');
    }

    public function test_a_later_check_leaves_an_expired_grant_as_it_was(): void
    {
        $this->stayWithinTheDay();
        $this->logInMember(Member::factory()->create());
        $first = $this->issued();
        $this->travel(601)->seconds();

        $this->issued();

        $this->assertNull(ReauthGrant::findOrFail($first)->revoked_at);
    }

    public function test_a_later_check_revokes_the_earlier_grant(): void
    {
        $this->logInMember(Member::factory()->create());
        $first = $this->issued();
        $second = $this->issued();

        $this->assertNotNull(ReauthGrant::find($first)?->revoked_at);
        // The form of an older tab carries the earlier id, which the session no longer holds.
        $this->assertAskedAgain($this->save($first));
        // A slow answer wrote the earlier id back over the session.
        $this->withSession([ReauthGrants::SLOT.'.email-change' => $first]);
        $this->assertAskedAgain($this->save($first));

        $this->withSession([ReauthGrants::SLOT.'.email-change' => $second]);
        $this->save($second)->assertRedirect(route('member.config', ['category' => 'email']));
    }

    /** @return array<string, array{Closure(self, Member, string): void}> */
    public static function changesSinceTheCheck(): array
    {
        return [
            'another member' => [fn (self $test, Member $member, string $grant) => ReauthGrant::whereKey($grant)->update(['member_id' => Member::factory()->create()->getKey()])],
            'another purpose' => [fn (self $test, Member $member, string $grant) => ReauthGrant::whereKey($grant)->update(['purpose' => ReauthPurpose::Withdrawal->value])],
            'a subject' => [fn (self $test, Member $member, string $grant) => ReauthGrant::whereKey($grant)->update(['subject' => ReauthGrants::digest('subject', '1')])],
            'another login' => [fn (self $test, Member $member, string $grant) => session()->put(Auth::guard('member')->loginKeyName(), Str::random(32))],
            'a passkey added' => [fn (self $test, Member $member, string $grant) => $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []])],
            'a confirmed authenticator app' => [function (self $test, Member $member, string $grant): void {
                app(EnableTwoFactorAuthentication::class)($member, force: true);
                $member->forceFill(['two_factor_confirmed_at' => now()])->save();
            }],
            'the lifetime passed' => [fn (self $test, Member $member, string $grant) => $test->travel(ReauthPurpose::EmailChange->grantSeconds() + 1)->seconds()],
        ];
    }

    /** @param  Closure(self, Member, string): void  $change */
    #[DataProvider('changesSinceTheCheck')]
    public function test_a_grant_is_refused_once_what_it_names_has_changed(Closure $change): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        $grant = $this->issued();
        $shown = fn (): ?string => ReauthGrants::pending(session()->driver(), $member->fresh(), ReauthPurpose::EmailChange)?->id;
        $this->assertSame($grant, $shown());

        $change($this, $member, $grant);

        $this->assertNull($shown(), 'the form opens on a check the save refuses');
        $this->assertAskedAgain($this->save($grant));
        $this->assertNull(ReauthGrant::find($grant)?->used_at);
    }

    public function test_a_failed_write_leaves_the_grant_unused_for_a_retry(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        $grant = $this->issued();
        $fail = true;
        DB::beforeExecuting(function (string $query) use (&$fail): void {
            if ($fail && preg_match('/^insert into ["`]email_change_requests["`]/i', $query) === 1) {
                throw new RuntimeException('the write failed');
            }
        });

        $this->save($grant)->assertServerError();
        $this->assertNull(ReauthGrant::find($grant)?->used_at);

        $fail = false;
        $this->save($grant)->assertRedirect(route('member.config', ['category' => 'email']));
        $this->assertSame(1, EmailChangeRequest::count());
    }

    public function test_a_login_replaced_in_the_same_session_ends_with_its_grants(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        $grant = $this->issued();
        $before = ReauthLogin::identifier(session()->driver());
        session(['authToken' => 'x', 'authRequest' => 'y']);

        Auth::guard('member')->login(Member::factory()->create());

        $this->assertNotNull(ReauthGrant::find($grant)?->revoked_at);
        $this->assertTrue(ReauthEnding::whereKey(ReauthLogin::digest((string) $before))->exists());
        $this->assertNotSame($before, ReauthLogin::identifier(session()->driver()));
        $this->assertFalse(session()->has('authToken') || session()->has('authRequest') || session()->has(ReauthGrants::SLOT));
    }

    public function test_an_ending_is_written_once_and_outlives_the_login(): void
    {
        $member = Member::factory()->create();
        $this->freezeSecond();
        ReauthLogin::end($member->getKey(), 'login-a', now()->getTimestamp());
        $expires = ReauthEnding::sole()->expires_at;

        $this->travel(5)->minutes();
        ReauthLogin::end($member->getKey(), 'login-a', now()->getTimestamp());

        $this->assertSame($expires, ReauthEnding::sole()->expires_at);
        $absolute = Auth::guard('member')->absoluteMinutes();
        $this->assertNotNull($absolute);
        $this->assertSame(now()->subMinutes(5)->getTimestamp() + $absolute * 60 + ReauthGrants::LONGEST_SECONDS, $expires);
    }

    public function test_a_logout_after_the_member_is_gone_writes_nothing(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        DB::table('members')->where('id', $member->getKey())->delete();

        event(new Logout('member', $member));

        $this->assertSame(0, ReauthEnding::count());
    }

    public function test_a_login_past_its_absolute_lifetime_is_refused_after_its_ending_was_pruned(): void
    {
        $member = Member::factory()->create();
        $grant = $this->grantFor($member, ReauthPurpose::EmailChange);
        $session = session()->driver();
        ReauthLogin::end($member->getKey(), (string) ReauthLogin::identifier($session), (int) $session->get(Auth::guard('member')->signedInAtKey()));

        $this->travel((int) Auth::guard('member')->absoluteMinutes() + 11)->minutes();
        app(Housekeeping::class)->run();
        $this->assertSame(0, ReauthEnding::count());

        $this->assertFalse(DB::transaction(fn (): bool => ReauthLogin::holds($session, Member::whereKey($member->getKey())->lockForUpdate()->sole())));
        $this->assertSame(0, ReauthGrant::whereKey($grant)->count());
    }

    public function test_the_claim_refuses_a_login_past_its_absolute_lifetime_where_nothing_else_stopped_the_request(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        $session = session()->driver();
        $session->put(Auth::guard('member')->signedInAtKey(), now()->getTimestamp() - (int) Auth::guard('member')->absoluteMinutes() * 60 + 30);
        $grant = $this->grantFor($member, ReauthPurpose::EmailChange);
        $this->travel(31)->seconds();

        $this->expectException(ReauthGrantRefused::class);
        DB::transaction(fn () => ReauthGrants::claim($session, Member::whereKey($member->getKey())->lockForUpdate()->sole(), ReauthPurpose::EmailChange, null, $grant));
    }

    public function test_housekeeping_prunes_only_what_has_expired(): void
    {
        $this->freezeSecond();
        $member = Member::factory()->create();
        $live = $this->grantFor($member, ReauthPurpose::EmailChange);
        ReauthEnding::insert(['login_key' => 'gone', 'member_id' => $member->getKey(), 'expires_at' => now()->getTimestamp()]);
        ReauthEnding::insert(['login_key' => 'kept', 'member_id' => $member->getKey(), 'expires_at' => now()->getTimestamp() + 1]);

        app(Housekeeping::class)->run();

        $this->assertSame([$live], ReauthGrant::pluck('id')->all());
        $this->assertSame(['kept'], ReauthEnding::pluck('login_key')->all());
    }

    public function test_the_check_spends_a_totp_code_once_and_a_wrong_password_compares_none(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->logInMember($member);

        $this->confirm(['current_password' => 'wrong-password', 'code' => '000000'])->assertJsonValidationErrors('current_password');
        $this->assertNull(Cache::get('reauth-code-failures|'.$member->getKey()));

        $code = $this->otp($member);
        $this->confirm(['current_password' => 'password', 'code' => $code])->assertCreated();
        $this->confirm(['current_password' => 'password', 'code' => $code])->assertJsonValidationErrors('code');
    }

    public function test_the_check_spends_the_recovery_code_it_takes(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $code = $member->recoveryCodes()[0];
        $this->logInMember($member);

        $this->confirm(['current_password' => 'password', 'recovery_code' => $code])->assertCreated();

        $this->assertNotContains($code, $member->fresh()->recoveryCodes());
        $this->confirm(['current_password' => 'password', 'recovery_code' => $code])->assertJsonValidationErrors('recovery_code');
    }

    public function test_the_check_moves_the_session_to_a_new_id_and_keeps_the_login(): void
    {
        $this->logInMember(Member::factory()->create());
        $id = str_repeat('a', 40);
        $login = ReauthLogin::identifier(session()->driver());
        $token = session()->token();

        $this->withCookie((string) config('session.cookie'), $id)->issued();

        $this->assertNotSame($id, session()->getId());
        $this->assertSame($login, ReauthLogin::identifier(session()->driver()));
        $this->assertSame($token, session()->token());
    }

    public function test_a_form_check_returns_to_the_purposes_page_with_the_grant_in_its_form(): void
    {
        $this->logInMember(Member::factory()->create());

        $this->post('/member/reauth/email-change', ['current_password' => 'password'])
            ->assertRedirect(route('member.config', ['category' => 'email']));
        $grant = (string) ReauthGrant::value('id');

        $this->get(route('member.config', ['category' => 'email']))->assertOk()
            ->assertSee('name="reauth_grant" value="'.$grant.'"', false);
    }

    public function test_a_purpose_still_on_the_proof_path_has_no_identity_check(): void
    {
        $this->logInMember(Member::factory()->create());

        $this->postJson('/member/reauth/ai-account-delete', ['current_password' => 'password'])->assertMethodNotAllowed();
        $this->get('/member/reauth/ai-account-delete')->assertNotFound();
        $this->get('/member/reauth/unknown')->assertNotFound();
        $this->assertSame(0, ReauthGrant::count());
    }

    public function test_a_session_from_before_login_identifiers_finds_no_identity_check_for_a_purpose_on_proofs(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');

        $this->postJson('/member/reauth/ai-account-delete', ['current_password' => 'password'])->assertMethodNotAllowed();
        $this->assertAuthenticated('member');
    }

    public function test_a_session_from_before_login_identifiers_signs_in_again_before_anything_is_verified(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->actingAs($member, 'member');
        $code = $this->otp($member);

        $this->confirm(['current_password' => 'password', 'code' => $code])
            ->assertUnauthorized()->assertJsonPath('reason', 'relogin');
        $this->assertGuest('member');
        $this->assertSame(0, ReauthGrant::count());
        $this->assertNull(Cache::get('reauth-code-failures|'.$member->getKey()));

        $this->logInMember($member);
        $this->confirm(['current_password' => 'password', 'code' => $code])->assertCreated();
    }

    public function test_a_classic_session_from_before_login_identifiers_is_sent_to_sign_in(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');

        $this->post('/member/reauth/email-change', ['current_password' => 'password'])->assertRedirect(route('login'));
        $this->assertGuest('member');
    }

    public function test_the_limiters_are_split_between_the_check_and_the_credential_saves(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);

        foreach (range(1, 5) as $ignored) {
            $this->confirm(['current_password' => 'wrong-password'])->assertUnprocessable();
        }
        $this->confirm()->assertTooManyRequests();

        foreach (['member.config.password', 'member.config.withdrawal'] as $name) {
            $this->assertContains('throttle:member-credential-write', Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [], $name);
        }
        $this->post('/member/config/password', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange), 'password' => 'new-secret-pass', 'password_confirmation' => 'new-secret-pass'])
            ->assertSessionHasNoErrors();
    }
}
