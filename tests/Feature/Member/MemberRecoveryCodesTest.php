<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Home\UnreadCounts;
use App\Features\Member\Actions\EnableMemberMfa;
use App\Features\Member\MemberConfigCategory;
use App\Models\Member;
use App\Notifications\Member\MfaEnabledNotification;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Passkey;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\Concerns\RecordsViteEntries;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class MemberRecoveryCodesTest extends TestCase
{
    use RecordsViteEntries;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['classic' => ['classic'], 'modern' => ['modern']];
    }

    private function useSurface(string $surface): void
    {
        config(['openpne.surface_mode' => $surface === 'classic' ? 'classic_only' : 'modern_only']);
    }

    private function recoveryPage(string $surface): string
    {
        return $surface === 'classic' ? '/member/config?category=recoveryCodes' : '/member/config/recovery-codes';
    }

    private function passkeysPage(string $surface): string
    {
        return $surface === 'classic' ? '/member/config?category=passkey' : '/member/config/passkeys';
    }

    private function mfaPage(string $surface): string
    {
        return $surface === 'classic' ? '/member/config?category=mfa' : '/member/config/mfa';
    }

    private function otp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->fresh()->two_factor_secret));
    }

    private function withPasskey(Member $member): Member
    {
        $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);

        return $member->fresh();
    }

    /** @return list<string> */
    private function mintCodes(Member $member): array
    {
        app(GenerateNewRecoveryCodes::class)($member);

        return $member->fresh()->recoveryCodes();
    }

    private function withConfirmedTotp(Member $member): Member
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private ?string $setupGrant = null;

    /** A passkey holder's set-up is made directly, so no recovery code a password check would take leaves the codes these tests count. */
    private function startTotp(Member $member): void
    {
        $this->logInMember($member);
        if ($member->passkeys()->exists()) {
            app(EnableMemberMfa::class)($member->fresh());
            $this->setupGrant = $this->grantFor($member, ReauthPurpose::MfaSetup, subject: decrypt($member->fresh()->two_factor_secret));

            return;
        }
        $this->setupGrant = $this->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => (string) (int) $member->fresh()->mfa_setup_version])
            ->assertCreated()
            ->json('grant');
    }

    private function removePasskeyWithPasskey(Member $member): TestResponse
    {
        $this->logInMember($member);
        $id = (string) $member->passkeys()->first()->getKey();
        PasskeyProof::issue(app('session.store'), $member, ReauthPurpose::PasskeyRemove, $id);

        return $this->delete('/member/config/passkeys/'.$id);
    }

    private function registerPasskey(Member $member): void
    {
        $proof = ['current_password' => 'password'] + ($member->hasEnabledTwoFactorAuthentication() ? ['code' => $this->otp($member)] : []);
        $reply = $this->logInMember($member)->postJson('/member/reauth/passkey-add', $proof)->assertCreated();
        $this->postJson('/member/config/passkeys', ['credential' => FakeAuthenticator::forApp()->attest((array) $reply->json('options')), 'reauth_grant' => $reply->json('grant')])->assertOk();
    }

    private function proveWithPasskey(Member $member): void
    {
        PasskeyProof::issue(app('session.store'), $member, ReauthPurpose::MfaRecoveryCodes);
    }

    /** @param  list<string>  $codes */
    private function assertShowsCodes(string $surface, TestResponse $response, array $codes): void
    {
        $this->assertCount(8, $codes);
        $response->assertOk()->assertHeader('Cache-Control', 'no-store, no-transform, private');

        if ($surface === 'classic') {
            $response->assertSee($codes[0], false)->assertSee($codes[7], false)
                ->assertDontSee(route('member.config.mfa.recovery'), false);
        } else {
            $response->assertInertia(fn (Assert $page) => $page
                ->component('member/config/recovery-codes')
                ->hasFlash('recoveryCodes', $codes)
                ->missing('recoveryCodes')
                ->missing('codes'));
        }

        $this->assertStringNotContainsString($codes[0], serialize(session()->all()));
    }

    private function assertBackTo(string $surface, TestResponse $response, string $from, string $label): void
    {
        if ($surface === 'classic') {
            $category = $from === 'mfa' ? MemberConfigCategory::Mfa : MemberConfigCategory::Passkey;
            $response->assertSee('<a href="'.e(route('member.config', ['category' => $category->value])).'">'.e($label).'</a>', false);
        } else {
            $response->assertInertia(fn (Assert $page) => $page->where('arrivedFrom', $from));
        }
    }

    /** @param  list<string>  $codes */
    private function assertShowsNoCodes(TestResponse $response, array $codes): void
    {
        $response->assertOk();
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $response->getContent());
        }
        $this->assertStringNotContainsString('recoveryCodes":[', $response->getContent());
    }

    #[DataProvider('surfaces')]
    public function test_the_first_second_factor_confirmed_shows_new_codes_once_on_the_recovery_page(string $surface): void
    {
        $this->useSurface($surface);
        $member = Member::factory()->create();
        $this->startTotp($member);

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp($member), 'reauth_grant' => $this->setupGrant])
            ->assertRedirect($this->recoveryPage($surface))
            ->assertSessionHas('status');
        $codes = $member->fresh()->recoveryCodes();
        $this->assertStringNotContainsString($codes[0], serialize(session()->all()));

        $vite = $this->recordViteEntries();
        $shown = $this->get($this->recoveryPage($surface));
        $this->assertShowsCodes($surface, $shown, $codes);
        $this->assertBackTo($surface, $shown, 'mfa', __('Back to the authenticator app'));
        if ($surface === 'classic') {
            $this->assertContains('resources/js/shown-once-classic.ts', $vite->entries);
        }
        $this->assertShowsNoCodes($this->get($this->recoveryPage($surface)), $codes);
    }

    #[DataProvider('surfaces')]
    public function test_a_confirm_sent_twice_still_leads_to_the_new_codes(string $surface): void
    {
        $this->useSurface($surface);
        $member = Member::factory()->create();
        $this->startTotp($member);
        $form = ['code' => $this->otp($member), 'reauth_grant' => $this->setupGrant];
        $this->post('/member/config/mfa/confirm', $form)->assertRedirect($this->recoveryPage($surface));
        $codes = $member->fresh()->recoveryCodes();

        $this->post('/member/config/mfa/confirm', $form)->assertRedirect($this->recoveryPage($surface))->assertSessionHas('status');

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
        $this->assertShowsCodes($surface, $this->get($this->recoveryPage($surface)), $codes);
        // Once the codes were shown, the same form leads to the set-up page.
        $this->post('/member/config/mfa/confirm', $form)->assertRedirect($this->mfaPage($surface));
        $this->assertShowsNoCodes($this->get($this->recoveryPage($surface)), $codes);
        Notification::assertSentToTimes($member, MfaEnabledNotification::class, 1);
    }

    #[DataProvider('surfaces')]
    public function test_the_first_passkey_moves_its_page_to_the_recovery_page_once(string $surface): void
    {
        $this->useSurface($surface);
        $member = Member::factory()->create();
        $this->registerPasskey($member);
        $codes = $member->fresh()->recoveryCodes();

        $this->get($this->passkeysPage($surface))
            ->assertRedirect($this->recoveryPage($surface))
            ->assertSessionHas('status', __('The passkey has been registered.'));
        $shown = $this->get($this->recoveryPage($surface));
        $this->assertShowsCodes($surface, $shown, $codes);
        $this->assertBackTo($surface, $shown, 'passkey', __('Back to passkeys'));
    }

    #[DataProvider('surfaces')]
    public function test_only_the_load_right_after_the_registration_moves(string $surface): void
    {
        $this->useSurface($surface);
        $member = Member::factory()->create();
        $this->registerPasskey($member);

        $this->get($this->passkeysPage($surface))->assertRedirect($this->recoveryPage($surface));
        $this->assertShowsNoCodes($this->get($this->passkeysPage($surface)), $member->fresh()->recoveryCodes());
    }

    #[DataProvider('surfaces')]
    public function test_a_passkey_added_beside_a_totp_holding_codes_mints_nothing_and_stays(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withConfirmedTotp(Member::factory()->create());
        $codes = $member->recoveryCodes();
        $this->registerPasskey($member);

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
        $this->assertShowsNoCodes($this->get($this->passkeysPage($surface)), $codes);
        $this->assertShowsNoCodes($this->get($this->recoveryPage($surface)), $codes);
    }

    #[DataProvider('surfaces')]
    public function test_a_totp_confirmed_beside_a_passkey_holding_codes_mints_nothing_and_stays(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey(Member::factory()->create());
        $codes = $this->mintCodes($member);
        $this->startTotp($member);

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp($member), 'reauth_grant' => $this->setupGrant])->assertRedirect($this->mfaPage($surface));

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
        $this->assertShowsNoCodes($this->get($this->recoveryPage($surface)), $codes);
    }

    #[DataProvider('surfaces')]
    public function test_a_totp_confirmed_beside_a_passkey_without_codes_moves_to_the_create_form(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey(Member::factory()->create());
        $this->startTotp($member);

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp($member), 'reauth_grant' => $this->setupGrant])->assertRedirect($this->recoveryPage($surface));
        $this->assertNull($member->fresh()->two_factor_recovery_codes);

        $response = $this->get($this->recoveryPage($surface))->assertOk();
        if ($surface === 'classic') {
            $response->assertSee(__('Create recovery codes'))->assertSee('name="from" value="mfa"', false);
            $this->get('/member/reauth/mfa-recovery-codes?from=mfa')->assertSee(__('Enter the next code your authenticator app shows.'))
                ->assertSee('method=totp&amp;from=mfa', false);
        } else {
            $response->assertInertia(fn (Assert $page) => $page
                ->where('count', 0)->where('hasTotp', true)->where('hasPasskey', true)->where('arrivedFrom', 'mfa')
                ->missingFlash('recoveryCodes'));
        }
    }

    #[DataProvider('surfaces')]
    public function test_a_passkey_added_beside_a_totp_whose_codes_are_spent_moves_to_the_create_form(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withConfirmedTotp(Member::factory()->create());
        $member->forceFill(['two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode([]))])->save();
        $this->registerPasskey($member);

        $this->assertSame([], $member->fresh()->recoveryCodes());
        $this->get($this->passkeysPage($surface))
            ->assertRedirect($this->recoveryPage($surface))
            ->assertSessionHas('status', __('The passkey has been registered.'));
    }

    #[DataProvider('surfaces')]
    public function test_the_form_reads_create_or_create_new_by_the_count(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey(Member::factory()->create());

        $none = $this->logInMember($member)->get($this->recoveryPage($surface))->assertOk();
        $this->mintCodes($member);
        $some = $this->logInMember($member->fresh())->get($this->recoveryPage($surface))->assertOk();

        if ($surface === 'classic') {
            $none->assertSee(__('Create recovery codes'))->assertDontSee(__('Create new recovery codes'));
            $some->assertSee(__('Create new recovery codes'))->assertSee(__(':count codes left', ['count' => 8]));
        } else {
            $none->assertInertia(fn (Assert $page) => $page->where('count', 0));
            $some->assertInertia(fn (Assert $page) => $page->where('count', 8));
        }
    }

    #[DataProvider('surfaces')]
    public function test_a_member_without_a_second_factor_has_no_row_and_no_form(string $surface): void
    {
        $this->useSurface($surface);
        $member = Member::factory()->create();

        $page = $this->logInMember($member)->get($this->recoveryPage($surface))->assertOk();
        if ($surface === 'classic') {
            $page->assertSee(__('Recovery codes come with two-factor authentication. Set it up first.'))
                ->assertDontSee(route('member.config.mfa.recovery'), false);
            $this->get('/member/config?category=mfa')->assertDontSee('category=recoveryCodes', false);
            $this->logInMember($this->withPasskey($member))->get('/member/config?category=mfa')->assertSee('category=recoveryCodes', false);
        } else {
            $page->assertInertia(fn (Assert $p) => $p->where('hasTotp', false)->where('hasPasskey', false));
            $this->get('/member/config')->assertInertia(fn (Assert $p) => $p->missing('form.recoveryCodes'));
            $this->logInMember($this->withPasskey($member))->get('/member/config')
                ->assertInertia(fn (Assert $p) => $p->where('form.recoveryCodes.count', 0));
        }
    }

    #[DataProvider('surfaces')]
    public function test_a_passkey_only_member_cannot_make_codes_with_the_password_alone(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey(Member::factory()->create());

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password'])
            ->assertSessionHasErrors(['current_password' => __('Please confirm it is you with a passkey.')]);
        $this->assertNull($member->fresh()->two_factor_recovery_codes);

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes')
            ->assertSessionHasErrors(['current_password' => __('Please confirm it is you with a passkey.')]);
        $this->assertNull($member->fresh()->two_factor_recovery_codes);
    }

    #[DataProvider('surfaces')]
    public function test_a_passkey_only_member_makes_codes_with_a_passkey(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey(Member::factory()->create());
        $this->logInMember($member);
        $this->proveWithPasskey($member);

        if ($surface === 'classic') {
            $this->get('/member/reauth/mfa-recovery-codes')->assertSee('data-passkey-act', false)->assertDontSee('name="current_password"', false);
        }

        $this->post('/member/config/mfa/recovery-codes')->assertRedirect($this->recoveryPage($surface));

        $codes = $member->fresh()->recoveryCodes();
        $shown = $this->get($this->recoveryPage($surface));
        $this->assertShowsCodes($surface, $shown, $codes);
        if ($surface === 'classic') {
            $shown->assertSee('<a href="'.e(route('member.config', ['category' => 'recoveryCodes'])).'">'.e(__('Done')).'</a>', false);
        }
        if ($surface === 'modern') {
            $this->get('/member/config')->assertInertia(fn (Assert $p) => $p->where('form.recoveryCodes.count', 8));
        }
    }

    public function test_a_totp_confirmed_while_the_request_was_built_stops_a_passkey_only_proof(): void
    {
        $member = $this->withPasskey(Member::factory()->create());
        $this->logInMember($member);
        $this->proveWithPasskey($member);
        $this->withConfirmedTotp(Member::find($member->getKey()));
        $codes = $member->fresh()->recoveryCodes();

        $this->post('/member/config/mfa/recovery-codes')->assertSessionHasErrors('current_password');

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    #[DataProvider('surfaces')]
    public function test_a_failed_step_up_reveals_nothing(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withConfirmedTotp(Member::factory()->create());
        $codes = $member->recoveryCodes();

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
        $this->assertShowsNoCodes($this->get($this->recoveryPage($surface)), $codes);
    }

    #[DataProvider('surfaces')]
    public function test_new_codes_show_only_on_the_recovery_page(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey($this->withConfirmedTotp(Member::factory()->create()));

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertRedirect($this->recoveryPage($surface));
        $codes = $member->fresh()->recoveryCodes();

        $this->assertShowsNoCodes($this->get($this->mfaPage($surface)), $codes);
        $this->assertShowsNoCodes($this->get($this->passkeysPage($surface)), $codes);
    }

    /** A stale asset version answers the visit with 409, where inertia-laravel from 3.8.0 puts the pulled flash back into the session. */
    public function test_a_visit_from_a_stale_asset_version_leaves_no_codes_in_the_session(): void
    {
        $this->useSurface('modern');
        $member = $this->withConfirmedTotp(Member::factory()->create());

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertRedirect($this->recoveryPage('modern'));
        $codes = $member->fresh()->recoveryCodes();

        $this->get($this->recoveryPage('modern'), ['X-Inertia' => 'true', 'X-Inertia-Version' => 'stale'])
            ->assertStatus(409);

        $this->assertStoredSessionHoldsNoCodes($codes);
        $this->assertShowsCodes('modern', $this->get($this->recoveryPage('modern')), $codes);
        $this->assertStoredSessionHoldsNoCodes($codes);
        $this->assertShowsNoCodes($this->get($this->recoveryPage('modern')), $codes);
        $this->assertShowsNoCodes($this->get($this->mfaPage('modern')), $codes);
    }

    public function test_a_page_that_fails_while_it_is_built_leaves_no_codes_in_the_session(): void
    {
        $this->useSurface('modern');
        $member = $this->withConfirmedTotp(Member::factory()->create());

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertRedirect($this->recoveryPage('modern'));
        $codes = $member->fresh()->recoveryCodes();

        $flashedWhenItFailed = null;
        $this->app->bind(UnreadCounts::class, function () use (&$flashedWhenItFailed) {
            $flashedWhenItFailed = array_key_exists('recoveryCodes', Inertia::getFlashed());

            throw new RuntimeException('unread counts failed');
        });
        $this->get($this->recoveryPage('modern'))->assertServerError();

        $this->assertTrue($flashedWhenItFailed);
        $this->assertStoredSessionHoldsNoCodes($codes);
    }

    /** @param  list<string>  $codes */
    private function assertStoredSessionHoldsNoCodes(array $codes): void
    {
        $session = app('session')->driver();
        $stored = $session->getHandler()->read($session->getId());
        $this->assertStringContainsString('recovery_codes', $stored);
        $this->assertCount(8, $codes);
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $stored);
        }
    }

    #[DataProvider('surfaces')]
    public function test_codes_replaced_after_they_were_made_are_not_shown(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withConfirmedTotp(Member::factory()->create());

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertRedirect($this->recoveryPage($surface));
        $shown = $member->fresh()->recoveryCodes();
        $replaced = $this->mintCodes($member->fresh());

        // A real request reads the member afresh, which the guard's cached test instance would not.
        $this->logInMember($member->fresh());
        $this->assertShowsNoCodes($this->get($this->recoveryPage($surface)), [...$shown, ...$replaced]);
    }

    #[DataProvider('surfaces')]
    public function test_a_session_carrying_only_the_former_marker_shows_no_codes(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withConfirmedTotp(Member::factory()->create());

        $this->logInMember($member)->withSession(['mfa.show_recovery_codes' => true]);

        $this->assertShowsNoCodes($this->get($this->recoveryPage($surface)), $member->recoveryCodes());
        $this->assertShowsNoCodes($this->get($this->mfaPage($surface)), $member->recoveryCodes());
    }

    #[DataProvider('surfaces')]
    public function test_removing_a_passkey_while_codes_and_a_factor_remain_suggests_new_codes(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey($this->withPasskey(Member::factory()->create()));
        $codes = $this->mintCodes($member);

        $this->removePasskeyWithPasskey($member)->assertRedirect($this->passkeysPage($surface));

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
        $page = $this->get($this->passkeysPage($surface))->assertOk();
        if ($surface === 'classic') {
            $page->assertSee(__('If you did not remove it yourself, create new recovery codes as well.'));
        } else {
            $page->assertInertia(fn (Assert $p) => $p->where('remakeRecoveryCodes', true));
        }
    }

    #[DataProvider('surfaces')]
    public function test_removing_the_last_factor_drops_the_codes_without_a_suggestion(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey(Member::factory()->create());
        $this->mintCodes($member);

        $this->removePasskeyWithPasskey($member)->assertRedirect($this->passkeysPage($surface));

        $this->assertNull($member->fresh()->two_factor_recovery_codes);
        $page = $this->get($this->passkeysPage($surface))->assertOk();
        if ($surface === 'classic') {
            $page->assertDontSee(__('If you did not remove it yourself, create new recovery codes as well.'));
        } else {
            $page->assertInertia(fn (Assert $p) => $p->where('remakeRecoveryCodes', false));
        }
    }

    public function test_removing_a_passkey_beside_a_totp_keeps_the_codes(): void
    {
        $member = $this->withPasskey($this->withConfirmedTotp(Member::factory()->create()));
        $codes = $member->recoveryCodes();

        $this->logInMember($member)
            ->delete('/member/config/passkeys/'.$member->passkeys()->first()->getKey(), ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertSessionHasNoErrors();

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    #[DataProvider('surfaces')]
    public function test_disabling_totp_beside_a_passkey_drops_the_codes_and_says_so(string $surface): void
    {
        $this->useSurface($surface);
        $member = $this->withPasskey($this->withConfirmedTotp(Member::factory()->create()));

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertRedirect($this->mfaPage($surface));

        $this->assertNull($member->fresh()->two_factor_recovery_codes);
        $page = $this->get($this->mfaPage($surface))->assertOk();
        if ($surface === 'classic') {
            $page->assertSee(__('Removing the authenticator app made your recovery codes unusable as well.'))
                ->assertSee('category=recoveryCodes', false)
                ->assertDontSee(__('If you did not remove it yourself, create new recovery codes as well.'));
        } else {
            $page->assertInertia(fn (Assert $p) => $p->where('state', 'disabled')->where('recoveryCodesWentWithIt', true));
        }
    }

    public function test_disabling_the_only_factor_says_nothing_about_codes(): void
    {
        $member = $this->withConfirmedTotp(Member::factory()->create());

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertRedirect('/member/config?category=mfa');

        $this->get('/member/config?category=mfa')->assertDontSee(__('Removing the authenticator app made your recovery codes unusable as well.'));
    }

    /** @return array<string, array{\Closure(): (string|null)}> */
    public static function storedColumns(): array
    {
        return [
            'codes' => [fn (): string => Fortify::currentEncrypter()->encrypt(json_encode(['aaaaa-bbbbb']))],
            'none' => [fn (): ?string => null],
            'spent' => [fn (): string => Fortify::currentEncrypter()->encrypt(json_encode([]))],
        ];
    }

    /** @param  \Closure(): (string|null)  $column */
    #[DataProvider('storedColumns')]
    public function test_starting_and_cancelling_totp_leaves_a_passkey_holders_codes_alone(\Closure $column): void
    {
        $member = $this->withPasskey(Member::factory()->create());
        $member->forceFill(['two_factor_recovery_codes' => $column()])->save();
        $before = $member->fresh()->recoveryCodes();

        $this->startTotp($member);
        $this->assertSame($before, $member->fresh()->recoveryCodes());

        $this->post('/member/config/mfa/disable', ['version' => (string) $member->fresh()->mfa_setup_version])->assertSessionHasNoErrors();
        $this->assertNull($member->fresh()->two_factor_secret);
        $this->assertSame($before, $member->fresh()->recoveryCodes());
    }

    public function test_starting_and_cancelling_totp_leaves_a_first_timer_without_codes(): void
    {
        $member = Member::factory()->create();

        $this->startTotp($member);
        $this->assertNull($member->fresh()->two_factor_recovery_codes);

        $this->post('/member/config/mfa/disable', ['version' => (string) $member->fresh()->mfa_setup_version])->assertSessionHasNoErrors();
        $this->assertNull($member->fresh()->two_factor_recovery_codes);
    }

    public function test_a_passkey_registered_while_a_confirm_waits_for_the_lock_refuses_the_confirm(): void
    {
        $member = Member::factory()->create();
        $this->startTotp($member);
        $otp = $this->otp($member);
        $this->interleaveAtTheNextTransaction(fn () => $this->withPasskey($member));

        $this->post('/member/config/mfa/confirm', ['code' => $otp, 'reauth_grant' => $this->setupGrant])->assertSessionHasErrors();

        $this->assertNull($member->fresh()->two_factor_confirmed_at);
        $this->assertNull($member->fresh()->two_factor_recovery_codes);
        $this->assertNull(DB::table('reauth_grants')->where('id', $this->setupGrant)->value('used_at'));
    }

    public function test_a_passkey_registered_by_another_request_first_refuses_the_registration(): void
    {
        $member = Member::factory()->create();
        $reply = $this->logInMember($member)->postJson('/member/reauth/passkey-add', ['current_password' => 'password'])->assertCreated();
        $authenticator = FakeAuthenticator::forApp();
        $credential = $authenticator->attest((array) $reply->json('options'));
        $this->interleaveAtTheNextTransaction(fn () => $this->withPasskey($member));

        $this->postJson('/member/config/passkeys', ['credential' => $credential, 'reauth_grant' => $reply->json('grant')])
            ->assertJsonValidationErrors('reauth');

        $this->assertFalse(Passkey::where('credential_id', $authenticator->credentialId())->exists());
        $this->assertNull(DB::table('reauth_grants')->where('id', $reply->json('grant'))->value('used_at'));
    }

    /** Stands in for another request that commits just before the request under test takes the row lock. */
    private function interleaveAtTheNextTransaction(\Closure $concurrent): void
    {
        $fired = false;
        Event::listen(TransactionBeginning::class, function () use ($concurrent, &$fired) {
            if (! $fired) {
                $fired = true;
                $concurrent();
            }
        });
    }
}
