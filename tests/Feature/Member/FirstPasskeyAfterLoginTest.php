<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Models\Member;
use App\Models\ReauthGrant;
use App\Notifications\Member\PasskeyRegisteredNotification;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Passkeys\Passkey;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

/** docs/internals/security.md, "Member passkeys". */
class FirstPasskeyAfterLoginTest extends TestCase
{
    use RefreshDatabase;

    private const START = '/member/reauth/passkey-add/recent-login';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function signIn(Member $member): void
    {
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($member, 'member');
    }

    /** @param  TestResponse<Response>  $started */
    private function send(TestResponse $started, ?FakeAuthenticator $authenticator = null): TestResponse
    {
        return $this->postJson('/member/config/passkeys', [
            'credential' => ($authenticator ?? FakeAuthenticator::forApp())->attest((array) $started->json('options')),
            'reauth_grant' => $started->json('grant'),
        ]);
    }

    private function assertAskedForTheCheck(): void
    {
        $this->postJson(self::START)->assertConflict()->assertJson(['reason' => 'stale'])->assertJsonMissing(['options']);
        $this->assertSame(0, ReauthGrant::whereNull('used_at')->whereNull('revoked_at')->count());
    }

    public function test_a_first_passkey_is_added_right_after_signing_in_without_the_check(): void
    {
        $member = Member::factory()->create();
        $this->signIn($member);

        $this->get('/member/config/passkeys')->assertInertia(fn (Assert $page) => $page->where('recentLogin', true));
        $this->send($this->postJson(self::START)->assertCreated())->assertOk();

        $this->assertSame(1, $member->passkeys()->count());
        Notification::assertSentToTimes($member, PasskeyRegisteredNotification::class, 1);
        $this->get('/member/config/recovery-codes');
        $this->get('/member/config/passkeys')->assertInertia(fn (Assert $page) => $page->where('recentLogin', false));
        $this->assertAskedForTheCheck();
    }

    public function test_a_sign_in_with_an_authenticator_code_counts_and_the_first_step_alone_does_not(): void
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');

        $this->postJson(self::START)->assertUnauthorized();
        $this->post('/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp(decrypt($member->fresh()->two_factor_secret))]);

        $this->send($this->postJson(self::START)->assertCreated())->assertOk();
    }

    public function test_the_minutes_count_from_the_sign_in_whatever_the_session_did_since(): void
    {
        $member = Member::factory()->create();
        $this->freezeSecond();
        $this->signIn($member);

        $this->travel(300)->seconds();
        $this->postJson(self::START)->assertCreated();

        ReauthGrant::query()->delete();
        $this->travel(1)->seconds();
        $this->get('/member/config/passkeys')->assertInertia(fn (Assert $page) => $page->where('recentLogin', false));
        $this->assertAskedForTheCheck();

        // The check gives the session a new id, and a request resolves the login afresh; neither is a sign-in.
        $this->postJson('/member/reauth/email-change', ['current_password' => 'password'])->assertCreated();
        ReauthGrant::query()->delete();
        Auth::forgetGuards();
        $this->assertAskedForTheCheck();
    }

    public function test_a_clock_set_back_does_not_reopen_the_minutes(): void
    {
        $this->freezeSecond();
        $this->signIn(Member::factory()->create());

        $this->travel(-10)->seconds();

        $this->assertAskedForTheCheck();
    }

    public function test_a_session_with_no_sign_in_time_is_never_recent(): void
    {
        $this->signIn(Member::factory()->create());
        session()->forget([Auth::guard('member')->signedInAtKey(), Auth::guard('member')->loginKeyName()]);

        $this->get('/member/config/passkeys')->assertInertia(fn (Assert $page) => $page->where('recentLogin', false));
        $this->postJson(self::START)->assertUnauthorized();
        $this->assertGuest('member');
    }

    /** @return array<string, array{Closure(Member): mixed}> */
    public static function membersAsked(): array
    {
        return [
            'holding a passkey' => [fn (Member $member) => $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []])],
            'an administrator' => [fn (Member $member) => $member->forceFill(['admin_granted_at' => now()])->save()],
            'without an address' => [fn (Member $member) => $member->forceFill(['email' => null])->save()],
        ];
    }

    /** @param  Closure(Member): mixed  $become */
    #[DataProvider('membersAsked')]
    public function test_a_member_the_sign_in_does_not_count_for_passes_the_check(Closure $become): void
    {
        $member = Member::factory()->create();
        $this->signIn($member);
        $become($member);
        Auth::forgetGuards();

        $this->get('/member/config/passkeys')->assertInertia(fn (Assert $page) => $page->where('recentLogin', false));
        $this->assertAskedForTheCheck();
    }

    public function test_two_registrations_begun_at_once_add_one_passkey(): void
    {
        $member = Member::factory()->create();
        $this->signIn($member);
        $first = $this->postJson(self::START)->assertCreated();
        $held = session()->all();

        // Another device of the member's; the first one's grant would be revoked by the second's start, so it is made live again.
        $this->flushSession();
        Auth::forgetGuards();
        $this->signIn($member);
        $second = $this->postJson(self::START)->assertCreated();
        ReauthGrant::query()->update(['revoked_at' => null]);

        $this->send($second)->assertOk();
        $this->assertSame(1, Passkey::count());

        // The registration signed the first device out, so its login is given the new generation to reach the claim.
        $held[Auth::guard('member')->generationKey()] = (int) $member->fresh()->session_generation;
        $this->flushSession();
        Auth::forgetGuards();
        $this->withSession($held);
        $this->send($first)->assertStatus(422)->assertJsonValidationErrors('reauth');
        $this->assertSame(1, Passkey::count());
    }

    public function test_a_new_passkey_already_there_stops_a_registration_begun_before_it(): void
    {
        $member = Member::factory()->create();
        $this->signIn($member);
        $started = $this->postJson(self::START)->assertCreated();
        $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);

        $this->send($started)->assertStatus(422)->assertJsonValidationErrors('reauth');

        $this->assertSame(1, Passkey::count());
    }

    public function test_the_grant_opens_nothing_else(): void
    {
        $member = Member::factory()->create();
        $this->signIn($member);
        $grant = (string) $this->postJson(self::START)->assertCreated()->json('grant');

        $this->assertSame([ReauthPurpose::PasskeyAdd->value], ReauthGrant::pluck('purpose')->all());
        $this->postJson('/member/config/email', ['email' => 'new@example.com', 'reauth_grant' => $grant])->assertJsonValidationErrors('reauth');
        $this->postJson('/member/config/password', ['password' => 'a-Long-Enough-pass-9', 'password_confirmation' => 'a-Long-Enough-pass-9', 'reauth_grant' => $grant])
            ->assertJsonValidationErrors('reauth');
        foreach (ReauthPurpose::cases() as $purpose) {
            if ($purpose !== ReauthPurpose::PasskeyAdd) {
                $this->assertContains($this->postJson("/member/reauth/{$purpose->value}/recent-login")->status(), [404, 405], $purpose->value);
            }
        }
    }

    public function test_classic_goes_straight_to_the_registration_and_to_the_check_once_it_is_late(): void
    {
        $this->signIn(Member::factory()->create());

        $this->get('/member/config?category=passkey')->assertSee('action="'.url(self::START).'"', false);
        $this->post(self::START)->assertRedirect('/member/config?category=passkey');
        $this->get('/member/config?category=passkey')->assertSee('data-passkey-continue', false);

        $this->travel(301)->seconds();
        $this->get('/member/config?category=passkey')
            ->assertDontSee(self::START, false)
            ->assertSee('action="'.route('member.reauth.show', ['purpose' => 'passkey-add']).'"', false);
        $this->post(self::START)->assertRedirect(route('member.reauth.show', ['purpose' => 'passkey-add']));
    }

    public function test_the_start_takes_one_request_per_session(): void
    {
        $this->assertNotNull(Route::getRoutes()->getByName('member.reauth.recent_login')->locksFor());
    }
}
