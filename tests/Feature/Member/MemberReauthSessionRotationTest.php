<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\ActsAsAdmin;
use Tests\TestCase;

class MemberReauthSessionRotationTest extends TestCase
{
    use ActsAsAdmin;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function withPasskey(Member $member): Member
    {
        $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        app(GenerateNewRecoveryCodes::class)($member);

        return $member->fresh();
    }

    private function withTotp(Member $member): Member
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function otp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->fresh()->two_factor_secret));
    }

    /** Sends the next requests under a fixed session id, which the test then compares. */
    private function pinSession(): string
    {
        $id = Str::random(40);
        $this->withCookie(config('session.cookie'), $id);

        return $id;
    }

    /** @return array<string, array{string}> */
    public static function proofs(): array
    {
        return array_map(fn (string $proof): array => [$proof], array_combine($names = [
            'password alone', 'password and totp code', 'password and recovery code beside totp',
            'password and recovery code beside a passkey', 'passkey', 'proof verified inside the action',
        ], $names));
    }

    #[DataProvider('proofs')]
    public function test_a_verified_proof_moves_the_session_to_a_new_id_keeping_the_csrf_token(string $proof): void
    {
        $member = match ($proof) {
            'password alone' => $this->createAdmin(),
            'password and totp code', 'password and recovery code beside totp', 'proof verified inside the action' => $this->withTotp($this->createAdmin()),
            'password and recovery code beside a passkey', 'passkey' => $this->withPasskey($this->createAdmin()),
        };
        $this->logInMember($member)->get('/member/config')->assertOk();
        $token = session()->token();
        $before = $this->pinSession();

        $response = match ($proof) {
            'password alone' => $this->post(route('member.admin_entry.store'), ['current_password' => 'password']),
            'password and totp code' => $this->post(route('member.admin_entry.store'), ['current_password' => 'password', 'code' => $this->otp($member)]),
            'password and recovery code beside totp', 'password and recovery code beside a passkey' => $this->post(route('member.admin_entry.store'), [
                'current_password' => 'password', 'recovery_code' => $member->recoveryCodes()[0],
            ]),
            'passkey' => (function () use ($member) {
                PasskeyProof::issue(app('session.store'), $member, ReauthPurpose::AdminEntry);

                return $this->post(route('member.admin_entry.store'));
            })(),
            'proof verified inside the action' => $this->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->otp($member)]),
        };

        $response->assertSessionHasNoErrors();
        $this->assertNotSame($before, session()->getId());
        $this->assertSame($token, session()->token());
    }

    public function test_a_failed_proof_keeps_the_session_id(): void
    {
        $member = $this->withTotp($this->createAdmin());
        $before = $this->pinSession();

        foreach ([
            ['current_password' => 'wrong'],
            ['current_password' => 'password', 'code' => '000000'],
            ['current_password' => 'password', 'recovery_code' => 'aaaaa-bbbbb'],
        ] as $proof) {
            $this->logInMember($member)->post(route('member.admin_entry.store'), $proof)->assertSessionHasErrors();
            $this->assertSame($before, session()->getId());
        }
    }

    public function test_a_request_that_claims_a_grant_keeps_the_session_id(): void
    {
        $member = Member::factory()->create();
        $grant = $this->logInMember($member)->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])->assertCreated()->json('grant');
        $before = $this->pinSession();

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp($member), 'reauth_grant' => $grant])->assertSessionHasNoErrors();

        $this->assertNotNull($member->fresh()->two_factor_confirmed_at);
        $this->assertSame($before, session()->getId());
    }

    public function test_a_proof_rolled_back_with_its_action_keeps_the_session_id(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $codes = $member->recoveryCodes();
        $this->app->bind(GenerateNewRecoveryCodes::class, fn () => new class
        {
            public function __invoke(): void
            {
                throw new \RuntimeException('Minting failed.');
            }
        });
        $before = $this->pinSession();

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertServerError();

        $this->assertSame($before, session()->getId());
        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    public function test_a_proof_committed_before_the_purge_failed_stays_spent_under_the_new_id(): void
    {
        $member = $this->withPasskey(Member::factory()->create());
        $ai = Member::factory()->aiAccount($member)->create();
        $codes = $member->recoveryCodes();
        $this->mock(WithdrawMember::class, fn ($mock) => $mock->shouldReceive('purge')->andThrow(new \RuntimeException('Purging failed.')));
        $before = $this->pinSession();

        $this->logInMember($member)
            ->post(route('member.config.ai.destroy', $ai), ['current_password' => 'password', 'recovery_code' => $codes[0]])
            ->assertServerError();

        $this->assertNotSame($before, session()->getId());
        $this->assertNotContains($codes[0], $member->fresh()->recoveryCodes());
        $this->assertNotNull($ai->fresh()->withdrawal_started_at);
    }

    public function test_on_the_database_driver_the_move_deletes_the_old_id(): void
    {
        config(['session.driver' => 'database']);
        $member = $this->createAdmin();
        $before = Str::random(40);
        DB::table('sessions')->insert(['id' => $before, 'user_id' => $member->getKey(), 'payload' => base64_encode(serialize([])), 'last_activity' => now()->getTimestamp()]);

        $this->logInMember($member)
            ->withCookie(config('session.cookie'), $before)
            ->post(route('member.admin_entry.store'), ['current_password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertNotSame($before, session()->getId());
        $this->assertSame([session()->getId()], DB::table('sessions')->pluck('id')->all());
    }

    public function test_on_the_database_driver_this_device_stays_signed_in_under_the_new_id_while_others_are_signed_out(): void
    {
        config(['session.driver' => 'database']);
        $member = $this->withPasskey(Member::factory()->create());
        $before = Str::random(40);
        foreach ([$before, 'other-device-session'] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $member->getKey(), 'payload' => base64_encode(serialize([])), 'last_activity' => now()->getTimestamp()]);
        }

        $this->logInMember($member)
            ->withCookie(config('session.cookie'), $before)
            ->delete('/member/config/passkeys/'.$member->passkeys()->value('id'), ['current_password' => 'password', 'recovery_code' => $member->recoveryCodes()[0]])
            ->assertRedirect();

        $after = session()->getId();
        $this->assertNotSame($before, $after);
        $this->assertSame([$after], DB::table('sessions')->pluck('id')->all());
        $this->assertSame($member->getKey(), (int) DB::table('sessions')->where('id', $after)->value('user_id'));
    }

    public function test_on_the_database_driver_a_proof_verified_inside_the_action_leaves_only_the_new_id(): void
    {
        config(['session.driver' => 'database']);
        $member = $this->withTotp(Member::factory()->create());
        $before = Str::random(40);
        foreach ([$before, 'other-device-session'] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $member->getKey(), 'payload' => base64_encode(serialize([])), 'last_activity' => now()->getTimestamp()]);
        }

        $this->logInMember($member)
            ->withCookie(config('session.cookie'), $before)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $this->otp($member)])
            ->assertSessionHasNoErrors();

        $this->assertNull($member->fresh()->two_factor_secret);
        $this->assertSame([session()->getId()], DB::table('sessions')->pluck('id')->all());
        $this->assertNotSame($before, session()->getId());
    }
}
