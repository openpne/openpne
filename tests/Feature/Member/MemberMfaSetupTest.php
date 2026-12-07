<?php

namespace Tests\Feature\Member;

use App\Features\Member\Actions\EnableMemberMfa;
use App\Features\Member\Actions\ForceDisableMemberMfa;
use App\Http\Middleware\NoStore;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MemberMfaSetupTest extends TestCase
{
    use RefreshDatabase;

    private function start(Member $member, ?int $version = null, string $password = 'password'): TestResponse
    {
        return $this->logInMember($member)->postJson('/member/reauth/mfa-setup', [
            'current_password' => $password,
            'subject' => (string) ($version ?? (int) $member->fresh()->mfa_setup_version),
        ]);
    }

    private function otp(string $secret): string
    {
        return app(Google2FA::class)->getCurrentOtp($secret);
    }

    private function heldSecret(Member $member): ?string
    {
        $cipher = $member->fresh()->two_factor_secret;

        return $cipher === null ? null : decrypt($cipher);
    }

    public function test_the_check_starts_a_set_up_and_answers_its_secret_once(): void
    {
        $this->freezeSecond();
        $member = Member::factory()->create();

        $reply = $this->start($member)
            ->assertCreated()
            ->assertHeader('Cache-Control', NoStore::HEADER)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertJsonPath('expiresIn', 600);

        $fresh = $member->fresh();
        $this->assertSame($this->heldSecret($member), $reply->json('secret'));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $reply->json('qrCode'));
        $this->assertSame(1, $reply->json('version'));
        $this->assertSame(1, $fresh->mfa_setup_version);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertNull($fresh->two_factor_recovery_codes);

        $secret = (string) $reply->json('secret');
        $this->get('/member/config?category=mfa')->assertOk()->assertDontSee($secret, false)->assertDontSee('data:image/svg+xml;base64,', false);
        $this->get('/member/reauth/mfa-setup?subject=1')->assertOk()->assertDontSee($secret, false);
        config(['openpne.surface_mode' => 'modern_default']);
        $this->get('/member/config/mfa')
            ->assertHeader('Cache-Control', NoStore::HEADER)
            ->assertInertia(fn (Assert $page) => $page->where('state', 'pending')->where('version', 1)->missing('qrCode')->missing('secret'));
    }

    public function test_the_check_refuses_a_confirmed_factor_and_leaves_it(): void
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();
        $secret = $member->fresh()->two_factor_secret;

        $this->logInMember($member)
            ->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'code' => $this->otp((string) $this->heldSecret($member)), 'subject' => '0'])
            ->assertStatus(409)
            ->assertExactJson(['reason' => 'stale']);

        $this->assertSame($secret, $member->fresh()->two_factor_secret);
        $this->assertDatabaseCount('reauth_grants', 0);
    }

    public function test_a_second_start_from_the_same_page_rotates_nothing(): void
    {
        // A resend, or a second tab drawn from the same version.
        $member = Member::factory()->create();
        $first = $this->start($member, 0)->assertCreated()->json('secret');

        $this->start($member, 0)->assertStatus(409)->assertExactJson(['reason' => 'stale']);

        $this->assertSame($first, $this->heldSecret($member));
        $this->assertSame(1, $member->fresh()->mfa_setup_version);
    }

    public function test_an_old_start_after_a_cancel_rotates_nothing(): void
    {
        $member = Member::factory()->create();
        $this->start($member, 0)->assertCreated();
        $this->post('/member/config/mfa/disable', ['version' => '1'])->assertRedirect();
        $this->assertNull($member->fresh()->two_factor_secret);

        $this->start($member, 0)->assertStatus(409);
        $this->start($member, 1)->assertStatus(409);

        $this->assertNull($member->fresh()->two_factor_secret);
        $this->assertSame(2, $member->fresh()->mfa_setup_version);
    }

    public function test_a_cancel_drawn_before_a_restart_leaves_the_restarted_set_up(): void
    {
        $member = Member::factory()->create();
        $this->start($member, 0)->assertCreated();
        $restarted = $this->start($member, 1)->assertCreated()->json('secret');

        $this->post('/member/config/mfa/disable', ['version' => '1'])->assertRedirect();
        $this->post('/member/config/mfa/disable')->assertRedirect();
        $this->assertSame($restarted, $this->heldSecret($member));

        $this->post('/member/config/mfa/disable', ['version' => '2'])->assertRedirect();
        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_a_force_disable_turns_an_open_start_stale(): void
    {
        $member = Member::factory()->create();
        $this->start($member, 0)->assertCreated();
        app(ForceDisableMemberMfa::class)($member->fresh());

        $this->start($member, 1)->assertStatus(409);

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_a_wrong_password_leaves_the_version_for_a_retry_from_the_same_page(): void
    {
        $member = Member::factory()->create();

        $this->start($member, 0, 'wrong-password')->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame(0, $member->fresh()->mfa_setup_version);
        $this->assertNull($member->fresh()->two_factor_secret);

        $this->start($member, 0)->assertCreated();
    }

    public function test_a_grant_for_a_reopened_secret_confirms_nothing(): void
    {
        $member = Member::factory()->create();
        $grant = $this->start($member)->assertCreated()->json('grant');
        // Rotated without a check, so the grant stays unrevoked and only its subject no longer matches.
        DB::transaction(fn () => app(EnableMemberMfa::class)(Member::query()->lockForUpdate()->findOrFail($member->getKey())));
        $member->refresh();

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp((string) $this->heldSecret($member)), 'reauth_grant' => $grant])
            ->assertRedirect('/member/reauth/mfa-setup?subject=2')
            ->assertSessionHasErrors('reauth');

        $this->assertNull($member->fresh()->two_factor_confirmed_at);
    }

    public function test_rotating_a_pending_secret_keeps_the_recovery_codes(): void
    {
        $member = Member::factory()->create();
        $member->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(['aaaa-bbbb', 'cccc-dddd']))])->save();
        $codes = $member->fresh()->two_factor_recovery_codes;
        $rotate = fn () => DB::transaction(fn () => app(EnableMemberMfa::class)(Member::query()->lockForUpdate()->findOrFail($member->getKey())));

        $rotate();
        $first = $this->heldSecret($member);
        $rotate();

        $fresh = $member->fresh();
        $this->assertNotSame($first, $this->heldSecret($member));
        $this->assertSame($codes, $fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertSame(2, $fresh->mfa_setup_version);
    }

    public function test_confirm_spends_the_grant_once(): void
    {
        $member = Member::factory()->create();
        $reply = $this->start($member)->assertCreated();

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp((string) $reply->json('secret')), 'reauth_grant' => $reply->json('grant')])
            ->assertRedirect('/member/config?category=recoveryCodes');

        $fresh = $member->fresh();
        $this->assertNotNull($fresh->two_factor_confirmed_at);
        $this->assertSame(2, $fresh->mfa_setup_version);
        $this->assertNotNull(DB::table('reauth_grants')->where('id', $reply->json('grant'))->value('used_at'));
    }

    public function test_a_wrong_code_keeps_the_grant_and_classic_answers_the_set_up_again(): void
    {
        $member = Member::factory()->create();
        $reply = $this->start($member)->assertCreated();
        $secret = (string) $reply->json('secret');

        $this->post('/member/config/mfa/confirm', ['code' => '000000', 'reauth_grant' => $reply->json('grant')])
            ->assertUnprocessable()
            ->assertHeader('Cache-Control', NoStore::HEADER)
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertSee($secret, false)
            ->assertSee('value="'.$reply->json('grant').'"', false)
            ->assertSee(__('The authenticator app code is incorrect.'));
        $this->assertNull(DB::table('reauth_grants')->where('id', $reply->json('grant'))->value('used_at'));

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp($secret), 'reauth_grant' => $reply->json('grant')])
            ->assertRedirect('/member/config?category=recoveryCodes');
    }

    public function test_a_wrong_code_on_modern_puts_no_secret_in_the_session(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        $reply = $this->start($member)->assertCreated();

        $this->from('/member/config/mfa')
            ->post('/member/config/mfa/confirm', ['code' => '000000', 'reauth_grant' => $reply->json('grant')], ['X-Inertia' => 'true'])
            ->assertRedirect('/member/config/mfa')
            ->assertSessionHasErrors('code');

        $this->assertStringNotContainsString((string) $reply->json('secret'), serialize(session()->all()));
    }

    public function test_a_lapsed_grant_starts_the_check_again_with_a_new_secret(): void
    {
        $member = Member::factory()->create();
        $reply = $this->start($member)->assertCreated();

        $this->travel(11)->minutes();
        $this->post('/member/config/mfa/confirm', ['code' => $this->otp((string) $reply->json('secret')), 'reauth_grant' => $reply->json('grant')])
            ->assertRedirect('/member/reauth/mfa-setup?subject=1')
            ->assertSessionHasErrors('reauth');
        $this->assertNull($member->fresh()->two_factor_confirmed_at);

        $this->post('/member/reauth/mfa-setup', ['method' => 'password', 'subject' => '1', 'current_password' => 'password'])
            ->assertOk()
            ->assertDontSee((string) $reply->json('secret'), false)
            ->assertSee((string) $this->heldSecret($member), false);
    }

    /** A wrong code is what draws the set-up again, so only a refused grant before the code keeps the secret off the page. */
    public function test_a_lapsed_grant_with_a_wrong_code_draws_no_secret(): void
    {
        $member = Member::factory()->create();
        $reply = $this->start($member)->assertCreated();

        $this->travel(11)->minutes();
        $this->post('/member/config/mfa/confirm', ['code' => '000000', 'reauth_grant' => $reply->json('grant')])
            ->assertRedirect('/member/reauth/mfa-setup?subject=1')
            ->assertSessionHasErrors('reauth')
            ->assertSessionDoesntHaveErrors('code');
    }

    public function test_classic_runs_the_set_up_without_script(): void
    {
        $member = Member::factory()->create();

        $this->logInMember($member)->get('/member/config?category=mfa')
            ->assertOk()
            ->assertSee('action="'.route('member.reauth.show', ['purpose' => 'mfa-setup']).'"', false)
            ->assertSee('name="subject" value="0"', false);
        $this->get('/member/reauth/mfa-setup?subject=0')
            ->assertOk()
            ->assertSee('action="'.route('member.reauth.store', ['purpose' => 'mfa-setup']).'"', false)
            ->assertSee('name="subject" value="0"', false);

        $page = $this->post('/member/reauth/mfa-setup', ['method' => 'password', 'subject' => '0', 'current_password' => 'password'])
            ->assertOk()
            ->assertHeader('Cache-Control', NoStore::HEADER)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertSee('action="'.route('member.config.mfa.confirm').'"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('name="version" value="1"', false);
        $secret = (string) $this->heldSecret($member);
        $page->assertSee($secret, false);
        preg_match('/name="reauth_grant" value="([^"]+)"/', (string) $page->getContent(), $grant);

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp($secret), 'reauth_grant' => $grant[1] ?? ''])
            ->assertRedirect('/member/config?category=recoveryCodes');
        $this->assertNotNull($member->fresh()->two_factor_confirmed_at);
    }

    public function test_classic_a_start_sent_again_returns_to_the_set_up_page_and_rotates_nothing(): void
    {
        $member = Member::factory()->create();
        $start = ['method' => 'password', 'subject' => '0', 'current_password' => 'password'];
        $this->logInMember($member)->post('/member/reauth/mfa-setup', $start)->assertOk();
        $secret = $this->heldSecret($member);

        $this->post('/member/reauth/mfa-setup', $start)->assertRedirect('/member/config?category=mfa');
        $this->assertSame($secret, $this->heldSecret($member));
        $this->assertSame(1, $member->fresh()->mfa_setup_version);
    }

    /** The first set-up is version 0, a value a falsy filter drops from the URL. */
    public function test_classic_retries_a_first_set_up_from_the_page_a_wrong_password_returns_to(): void
    {
        $member = Member::factory()->create();

        $back = $this->logInMember($member)->from('/member/reauth/mfa-setup?subject=0')
            ->post('/member/reauth/mfa-setup', ['method' => 'password', 'subject' => '0', 'current_password' => 'wrong-password'])
            ->assertRedirect(route('member.reauth.show', ['purpose' => 'mfa-setup', 'method' => 'password', 'subject' => '0']))
            ->headers->get('Location');
        $this->get((string) $back)->assertOk()->assertSee('name="subject" value="0"', false);

        $this->post('/member/reauth/mfa-setup', ['method' => 'password', 'subject' => '0', 'current_password' => 'password'])
            ->assertOk()
            ->assertSee('name="version" value="1"', false);
    }

    public function test_classic_draws_a_pending_set_up_without_its_secret(): void
    {
        $member = Member::factory()->create();
        $secret = (string) $this->start($member)->assertCreated()->json('secret');

        $this->get('/member/config?category=mfa')
            ->assertOk()
            ->assertSee(__('Start the set-up again'))
            ->assertSee('name="subject" value="1"', false)
            ->assertSee('name="version" value="1"', false)
            ->assertDontSee($secret, false)
            ->assertDontSee('data:image/svg+xml;base64,', false);
    }

    public function test_the_confirm_takes_one_request_per_session_and_the_check_does_not(): void
    {
        $this->assertNotNull(Route::getRoutes()->getByName('member.config.mfa.confirm')->locksFor());
        $this->assertNull(Route::getRoutes()->getByName('member.reauth.store')->locksFor());
    }
}
