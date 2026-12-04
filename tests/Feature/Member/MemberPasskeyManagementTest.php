<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\VerifyReauthProof;
use App\Features\Member\Actions\DeleteMemberPasskey;
use App\Features\Member\Actions\RegisterMemberPasskey;
use App\Features\Member\PasskeyReauth;
use App\Models\Member;
use App\Notifications\Member\PasskeyRegisteredNotification;
use App\Notifications\Member\PasskeyRemovedNotification;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Uid\Uuid;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

class MemberPasskeyManagementTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureSecurityLog();
        Notification::fake();
    }

    private function memberWithTwoFactor(): Member
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function currentOtp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->two_factor_secret));
    }

    private function reauth(Member $member): void
    {
        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password'] + $this->secondFactor($member))
            ->assertSessionHasNoErrors();
    }

    /** @return array<string, string> */
    private function secondFactor(Member $member): array
    {
        $fresh = $member->fresh();

        return $fresh->passkeys()->exists() && ! $fresh->hasEnabledTwoFactorAuthentication() ? ['recovery_code' => $fresh->recoveryCodes()[0]] : [];
    }

    /** @return array<string, mixed> */
    private function registrationOptions(Member $member): array
    {
        return $this->actingAs($member)->getJson('/member/config/passkeys/options')->assertOk()->json('options');
    }

    /** An AAGUID the bundled table names, so the stored row takes that name. */
    private function namedAuthenticator(): FakeAuthenticator
    {
        $authenticator = FakeAuthenticator::forApp();
        $authenticator->aaguid = Uuid::fromString('ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4')->toBinary();

        return $authenticator;
    }

    private function register(Member $member, ?FakeAuthenticator $authenticator = null): Passkey
    {
        $authenticator ??= FakeAuthenticator::forApp();
        $this->reauth($member);
        $credential = $authenticator->attest($this->registrationOptions($member));

        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => $credential])
            ->assertOk();
        // The page reloads after every registration, which spends the move to the recovery codes page.
        $this->get('/member/config/passkeys');

        return Passkey::where('credential_id', $authenticator->credentialId())->firstOrFail();
    }

    private function insertOtherDeviceSession(Member $member): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'other-device-session', 'user_id' => $member->getKey(),
            'payload' => base64_encode('{}'), 'last_activity' => time(),
        ]);
    }

    public function test_a_registration_round_trip_stores_the_credential_under_user_id(): void
    {
        $member = Member::factory()->create();
        $authenticator = FakeAuthenticator::forApp();

        $passkey = $this->register($member, $authenticator);

        $this->assertSame($member->getKey(), $passkey->user_id);
        // The fake's AAGUID is in no table, so the row carries no name and the screen supplies one.
        $this->assertSame('', $passkey->name);
        $this->assertTrue($passkey->credential['backupEligible']);
        $this->assertTrue($passkey->credential['backupStatus']);
        // The relation is what every reader goes through; the vendor trait alone would query member_id.
        $this->assertTrue($member->passkeys()->whereKey($passkey->getKey())->exists());
        Notification::assertSentTo($member, PasskeyRegisteredNotification::class);
        $event = $this->assertOneSecurityEvent('passkey.registered');
        $this->assertSame((string) $member->getKey(), $event['member_id']);
        $this->assertSame((string) $passkey->getKey(), $event['passkey_id']);
    }

    public function test_options_and_store_need_the_reauth_window(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->getJson('/member/config/passkeys/options')->assertForbidden();
        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => ['id' => 'a', 'rawId' => 'a', 'type' => 'public-key', 'response' => []]])
            ->assertForbidden();
        $this->assertSame(0, Passkey::count());
    }

    public function test_a_wrong_password_never_opens_the_window(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'wrong-password'])
            ->assertSessionHasErrors('current_password');

        $this->assertFalse(PasskeyReauth::isFresh(app('session.store')));
        $this->actingAs($member)->getJson('/member/config/passkeys/options')->assertForbidden();
    }

    public function test_a_confirmed_factor_demands_a_second_factor_to_open_the_window(): void
    {
        $member = $this->memberWithTwoFactor();

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password'])
            ->assertSessionHasErrors('code');
        $this->assertFalse(PasskeyReauth::isFresh(app('session.store')));

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password', 'code' => '000000'])
            ->assertSessionHasErrors('code');
        $this->assertFalse(PasskeyReauth::isFresh(app('session.store')));

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertSessionHasNoErrors();
        $this->assertTrue(PasskeyReauth::isFresh(app('session.store')));
    }

    public function test_a_recovery_code_opens_the_window_and_is_consumed(): void
    {
        $member = $this->memberWithTwoFactor();
        $code = $member->recoveryCodes()[0];

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password', 'recovery_code' => $code])
            ->assertSessionHasNoErrors();

        $this->assertTrue(PasskeyReauth::isFresh(app('session.store')));
        $this->assertNotContains($code, $member->fresh()->recoveryCodes());
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('mfa.recovery_code_used')['member_id']);
    }

    public function test_a_wrong_password_never_spends_a_recovery_code_nor_burns_a_totp_code(): void
    {
        $member = $this->memberWithTwoFactor();
        $code = $member->recoveryCodes()[0];
        $otp = $this->currentOtp($member);

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'wrong-password', 'recovery_code' => $code])
            ->assertSessionHasErrors('current_password');
        $this->assertContains($code, $member->fresh()->recoveryCodes());

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'wrong-password', 'code' => $otp])
            ->assertSessionHasErrors('current_password');

        // The same code still opens the window: it was never marked used.
        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password', 'code' => $otp])
            ->assertSessionHasNoErrors();
        $this->assertTrue(PasskeyReauth::isFresh(app('session.store')));
    }

    public function test_a_reauth_racing_a_factor_change_fails_closed(): void
    {
        $member = Member::factory()->create();

        // Validated as "no factor" on the session's instance, then the factor goes live in the row
        // before the Action re-reads it.
        $this->app->bind(VerifyReauthProof::class, function () use ($member) {
            $row = $member->fresh();
            app(EnableTwoFactorAuthentication::class)($row, force: true);
            $row->forceFill(['two_factor_confirmed_at' => now()])->save();

            return new VerifyReauthProof;
        });

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password'])
            ->assertSessionHasErrors('current_password');
        $this->assertFalse(PasskeyReauth::isFresh(app('session.store')));
    }

    public function test_a_successful_registration_spends_the_window(): void
    {
        $member = Member::factory()->create();
        $this->register($member);

        $this->assertFalse(PasskeyReauth::isFresh(app('session.store')));
        $this->actingAs($member)->getJson('/member/config/passkeys/options')->assertForbidden();
    }

    public function test_a_cancelled_ceremony_keeps_the_window_and_a_stale_challenge_is_rejected(): void
    {
        $member = Member::factory()->create();
        $authenticator = FakeAuthenticator::forApp();
        $this->reauth($member);

        $first = $this->registrationOptions($member);
        // The browser prompt was dismissed; the page fetches fresh options for the retry.
        $second = $this->registrationOptions($member);
        $this->assertTrue(PasskeyReauth::isFresh(app('session.store')));

        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => $authenticator->attest($first)])
            ->assertUnprocessable();
        $this->assertSame(0, Passkey::count());

        // The challenge was pulled by the failed attempt, so even the fresh one needs a new fetch.
        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => $authenticator->attest($second)])
            ->assertUnprocessable();
    }

    public function test_the_window_lapses_after_fifteen_minutes(): void
    {
        $this->freezeTime();
        $member = Member::factory()->create();
        $this->reauth($member);

        $this->travel(15)->minutes();
        $this->actingAs($member)->getJson('/member/config/passkeys/options')->assertOk();

        $this->travel(1)->seconds();
        $this->actingAs($member)->getJson('/member/config/passkeys/options')->assertForbidden();
    }

    public function test_an_attestation_without_user_verification_is_refused(): void
    {
        $member = Member::factory()->create();
        $authenticator = FakeAuthenticator::forApp();
        $authenticator->userVerified = false;
        $this->reauth($member);

        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => $authenticator->attest($this->registrationOptions($member))])
            ->assertUnprocessable();
        $this->assertSame(0, Passkey::count());
    }

    public function test_an_attestation_from_another_origin_is_refused(): void
    {
        $member = Member::factory()->create();
        $authenticator = new FakeAuthenticator('https://evil.example');
        $this->reauth($member);

        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => $authenticator->attest($this->registrationOptions($member))])
            ->assertUnprocessable();
        $this->assertSame(0, Passkey::count());
    }

    public function test_a_credential_id_longer_than_the_column_is_refused_before_the_insert(): void
    {
        $member = Member::factory()->create();

        // A browser keeps rawId and the attested id equal; a hand-made body need not, and the
        // stored value is the attested one, so the short rawId must not get it past the check.
        $authenticator = FakeAuthenticator::forApp();
        $authenticator->attestedCredentialId = random_bytes(400);
        $this->reauth($member);
        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => $authenticator->attest($this->registrationOptions($member))])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credential');
        $this->assertSame(0, Passkey::count());

        $honest = FakeAuthenticator::forApp(credentialIdBytes: 400);
        $this->reauth($member);
        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => $honest->attest($this->registrationOptions($member))])
            ->assertUnprocessable();
        $this->assertSame(0, Passkey::count());
    }

    public function test_a_lapsed_window_answers_with_the_translated_reason(): void
    {
        $member = Member::factory()->create();
        $this->reauth($member);
        $this->travel(16)->minutes();

        $reason = __('Some time has passed since you confirmed your password. Please confirm it again.');
        $this->actingAs($member)->getJson('/member/config/passkeys/options')->assertForbidden()->assertJsonPath('message', $reason);
        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => ['id' => 'a', 'rawId' => 'a', 'type' => 'public-key', 'response' => []]])
            ->assertForbidden()->assertJsonPath('message', $reason);
    }

    public function test_an_unreadable_credential_is_refused_in_the_apps_own_words(): void
    {
        $member = Member::factory()->create();
        $this->reauth($member);

        // A non-empty response passes the field rules, so the refusal is the deserialiser's, not a required-rule's.
        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => ['id' => 'a', 'rawId' => 'a', 'type' => 'public-key', 'response' => ['clientDataJSON' => 'x']]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.credential.0', __('The passkey could not be read.'));
    }

    public function test_the_same_credential_cannot_be_registered_twice(): void
    {
        $authenticator = FakeAuthenticator::forApp();
        $this->register(Member::factory()->create(), $authenticator);
        $this->flushSession();

        $other = Member::factory()->create();
        $this->reauth($other);
        $this->actingAs($other)
            ->postJson('/member/config/passkeys', ['credential' => $authenticator->attest($this->registrationOptions($other))])
            ->assertUnprocessable();
        $this->assertSame(1, Passkey::count());
    }

    public function test_credential_ids_differing_only_in_case_are_distinct(): void
    {
        $member = Member::factory()->create();
        $member->passkeys()->create(['name' => 'a', 'credential_id' => 'AbC', 'credential' => []]);
        $member->passkeys()->create(['name' => 'b', 'credential_id' => 'abc', 'credential' => []]);

        $this->assertSame(1, Passkey::where('credential_id', 'AbC')->count());
        $this->assertSame(1, Passkey::where('credential_id', 'abc')->count());
    }

    public function test_the_name_comes_from_the_authenticator_not_from_the_client(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->namedAuthenticator();
        $this->reauth($member);

        $this->actingAs($member)
            ->postJson('/member/config/passkeys', [
                'name' => str_repeat('x', 500),
                'credential' => $authenticator->attest($this->registrationOptions($member)),
            ])
            ->assertOk();

        $this->assertSame('Google Password Manager', Passkey::firstOrFail()->name);
    }

    public function test_the_options_exclude_the_credentials_already_registered(): void
    {
        // What stops a second passkey from the same provider: the browser refuses an excluded one.
        $member = Member::factory()->create();
        $passkey = $this->register($member);
        $this->reauth($member);

        $excluded = collect($this->registrationOptions($member)['excludeCredentials'] ?? [])->pluck('id');

        $this->assertContains($passkey->credential_id, $excluded);
    }

    /** EdDSA (-8) would need the sodium extension, which docs/installing.md leaves out. */
    public function test_the_options_offer_only_algorithms_verified_without_sodium(): void
    {
        $member = Member::factory()->create();
        $this->reauth($member);

        $this->assertSame([-7, -257], collect($this->registrationOptions($member)['pubKeyCredParams'])->pluck('alg')->all());
    }

    public function test_an_ai_account_row_never_gains_a_passkey(): void
    {
        $owner = Member::factory()->create();
        $ai = Member::factory()->aiAccount($owner)->create();
        $authenticator = FakeAuthenticator::forApp();

        // No session can belong to an AI account; the Action refuses even if one did.
        $this->reauth($owner);
        $options = $this->registrationOptions($owner);
        $this->expectException(HttpException::class);
        app(RegisterMemberPasskey::class)(
            $ai,
            WebAuthn::fromJson(json_encode($authenticator->attest($options)), PublicKeyCredential::class),
            WebAuthn::fromJson(session('passkey.registration_options'), PublicKeyCredentialCreationOptions::class),
            app('session.store'),
        );
    }

    public function test_deleting_needs_the_password_and_revokes_other_sessions(): void
    {
        config(['session.driver' => 'database']);
        $member = Member::factory()->create();
        $passkey = $this->register($member);

        $this->actingAs($member)
            ->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'wrong-password'])
            ->assertSessionHasErrors('current_password');
        $this->assertSame(1, Passkey::count());

        $this->insertOtherDeviceSession($member);

        $this->actingAs($member)
            ->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password'] + $this->secondFactor($member))
            ->assertRedirect('/member/config?category=passkey');

        $this->assertSame(0, Passkey::count());
        $this->assertSame(0, DB::table('sessions')->where('id', 'other-device-session')->count());
        Notification::assertSentTo($member, PasskeyRemovedNotification::class);
        $this->assertSame((string) $passkey->getKey(), $this->assertOneSecurityEvent('passkey.removed')['passkey_id']);
    }

    public function test_deleting_keeps_the_session_that_asked(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->register($member);
        config(['session.driver' => 'database']);
        [$thisDevice, $otherDevice] = [Str::random(40), Str::random(40)];
        foreach ([$thisDevice, $otherDevice] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $member->getKey(), 'payload' => base64_encode('{}'), 'last_activity' => time()]);
        }
        $session = app('session.store');
        $session->setId($thisDevice);

        app(DeleteMemberPasskey::class)($member, $passkey->getKey(), ReauthProof::password('password', true, false, null, $member->fresh()->recoveryCodes()[0]), $session);

        $this->assertSame([$thisDevice], DB::table('sessions')->pluck('id')->all());
    }

    public function test_the_delete_request_passes_its_own_session_as_the_one_to_keep(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->register($member);
        $spy = new class(app(DeletePasskey::class)) extends DeleteMemberPasskey
        {
            public ?Session $kept = null;

            public function __invoke(Member $viewer, int $passkeyId, ReauthProof $proof, Session $keep): ?Passkey
            {
                $this->kept = $keep;

                return parent::__invoke($viewer, $passkeyId, $proof, $keep);
            }
        };
        $this->app->instance(DeleteMemberPasskey::class, $spy);

        $this->actingAs($member)->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password'] + $this->secondFactor($member))->assertRedirect();

        $this->assertSame($this->app['session.store'], $spy->kept);
    }

    public function test_deleting_someone_elses_or_a_missing_passkey_is_a_uniform_404(): void
    {
        $owner = Member::factory()->create();
        $passkey = $this->register($owner);
        $intruder = Member::factory()->create();

        $this->actingAs($intruder)
            ->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password'] + $this->secondFactor($intruder))
            ->assertNotFound();
        $this->actingAs($intruder)
            ->delete('/member/config/passkeys/999999', ['current_password' => 'password'])
            ->assertNotFound();
        $this->assertSame(1, Passkey::count());
        $this->assertSame([], $this->securityRecords('passkey.removed'));
    }

    public function test_a_double_delete_revokes_logs_and_mails_once(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->register($member);

        $this->actingAs($member)->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password'] + $this->secondFactor($member))->assertRedirect();
        $this->actingAs($member)->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password'] + $this->secondFactor($member))->assertNotFound();

        $this->assertCount(1, $this->securityRecords('passkey.removed'));
        Notification::assertSentToTimes($member, PasskeyRemovedNotification::class, 1);
    }

    public function test_the_first_passkey_revokes_other_sessions_and_later_ones_do_not(): void
    {
        $member = Member::factory()->create();
        $this->insertOtherDeviceSession($member);

        $this->register($member);

        $this->assertSame(0, DB::table('sessions')->where('id', 'other-device-session')->count());

        $this->insertOtherDeviceSession($member);
        $this->register($member);

        $this->assertSame(1, DB::table('sessions')->where('id', 'other-device-session')->count());
    }

    public function test_the_store_request_passes_its_own_session_as_the_one_to_keep(): void
    {
        $member = Member::factory()->create();
        $spy = new class(app(StorePasskey::class)) extends RegisterMemberPasskey
        {
            public ?Session $kept = null;

            public ?Session $own = null;

            public function __invoke(Member $viewer, PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options, Session $keep): array
            {
                $this->kept = $keep;
                $this->own = request()->session();

                return parent::__invoke($viewer, $credential, $options, $keep);
            }
        };
        $this->app->instance(RegisterMemberPasskey::class, $spy);

        $this->register($member);

        $this->assertNotNull($spy->kept);
        $this->assertSame($spy->own, $spy->kept);
    }

    public function test_the_first_passkey_of_a_member_with_totp_revokes_nothing(): void
    {
        $member = $this->memberWithTwoFactor();
        $this->insertOtherDeviceSession($member);

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertSessionHasNoErrors();
        $this->actingAs($member)
            ->postJson('/member/config/passkeys', ['credential' => FakeAuthenticator::forApp()->attest($this->registrationOptions($member))])
            ->assertOk();

        $this->assertSame(1, $member->passkeys()->count());
        $this->assertSame(1, DB::table('sessions')->where('id', 'other-device-session')->count());
    }

    public function test_the_mutating_routes_share_one_budget_that_fits_a_registration(): void
    {
        $member = Member::factory()->create();
        $authenticator = FakeAuthenticator::forApp();

        // reauth + store = 2 of 5; the options GET is exempt.
        $this->register($member, $authenticator);
        foreach (range(1, 3) as $i) {
            $this->actingAs($member)
                ->post('/member/config/passkeys/reauth', ['current_password' => 'wrong-password'])
                ->assertSessionHasErrors('current_password');
        }
        // The client maps this literal, so it is pinned here as well as in resources/js/lib/passkeys.test.ts.
        $this->actingAs($member)
            ->postJson('/member/config/passkeys/reauth', ['current_password' => 'wrong-password'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too Many Attempts.');

        $this->actingAs($member)->get('/member/config/passkeys')->assertOk();
    }

    public function test_the_modern_detail_page_and_hub_render_the_list_without_credential_material(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        $passkey = $this->register($member, $this->namedAuthenticator());

        $response = $this->actingAs($member)->get('/member/config/passkeys');
        $response->assertInertia(fn (Assert $page) => $page
            ->component('member/config/passkeys')
            ->has('passkeys', 1)
            ->where('passkeys.0.id', $passkey->getKey())
            ->where('passkeys.0.name', 'Google Password Manager')
            ->where('passkeys.0.synced', true)
            ->where('passkeys.0.deviceBound', false)
            ->where('requiresPassword', true)
            ->where('deviceBoundOnly', false));
        $this->assertStringNotContainsString($passkey->credential_id, $response->getContent());
        $this->assertStringNotContainsString('publicKey', $response->getContent());

        $this->actingAs($member)->get('/member/config')
            ->assertInertia(fn (Assert $page) => $page->component('member/config')->where('form.passkeys.count', 1));
    }

    public function test_an_unnamed_passkey_reaches_the_screen_as_one_the_page_can_name(): void
    {
        $member = Member::factory()->create();
        $this->register($member);

        $this->actingAs($member)->get('/member/config/passkeys')
            ->assertInertia(fn (Assert $page) => $page->where('passkeys.0.name', null));
    }

    public function test_a_member_holding_only_device_bound_passkeys_is_flagged(): void
    {
        $member = Member::factory()->create();
        $authenticator = FakeAuthenticator::forApp();
        $authenticator->backupEligible = false;
        $authenticator->backedUp = false;
        $this->register($member, $authenticator);

        $this->actingAs($member)->get('/member/config/passkeys')
            ->assertInertia(fn (Assert $page) => $page
                ->where('passkeys.0.synced', false)
                ->where('passkeys.0.deviceBound', true)
                ->where('deviceBoundOnly', true));
    }

    public function test_a_key_that_may_sync_but_has_not_yet_is_neither_synced_nor_device_bound(): void
    {
        // What the credential may do, not what it has done: the screen says nothing rather than
        // promising one device forever.
        $member = Member::factory()->create();
        $authenticator = FakeAuthenticator::forApp();
        $authenticator->backedUp = false;
        $this->register($member, $authenticator);

        $this->actingAs($member)->get('/member/config/passkeys')
            ->assertInertia(fn (Assert $page) => $page
                ->where('passkeys.0.synced', false)
                ->where('passkeys.0.deviceBound', false)
                ->where('deviceBoundOnly', false));
    }

    public function test_the_classic_category_renders_the_list_and_the_forms(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->register($member, $this->namedAuthenticator());

        $this->actingAs($member)->get('/member/config?category=passkey')
            ->assertOk()
            ->assertSee('id="member_config_passkeys"', false)
            ->assertSee('<strong>Google Password Manager</strong>', false)
            ->assertSee(route('member.config.passkeys.reauth'), false)
            ->assertSee(route('member.reauth.show', ['purpose' => 'passkey-remove']), false)
            ->assertSee('name="subject" value="'.$passkey->getKey().'"', false)
            ->assertDontSee($passkey->credential_id, false);
    }

    public function test_the_classic_category_offers_the_register_button_only_inside_the_window(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/member/config?category=passkey')
            ->assertDontSee('data-passkey-register', false);

        $this->reauth($member);
        $this->actingAs($member)->get('/member/config?category=passkey')
            ->assertSee('data-passkey-register', false)
            ->assertSee(route('member.config.passkeys.options'), false);
    }

    public function test_management_requires_authentication(): void
    {
        $this->get('/member/config/passkeys')->assertRedirect('/login');
        $this->getJson('/member/config/passkeys/options')->assertUnauthorized();
        $this->post('/member/config/passkeys/reauth', ['current_password' => 'password'])->assertRedirect('/login');
    }
}
