<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Models\Member;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

/** A read before the member lock fixes the snapshot, so the save's later plain reads would miss what committed while it waited on the lock. */
class ReauthClaimLockOrderTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function saves(): array
    {
        return [
            'email change' => ['email change'], 'password change' => ['password change'], 'withdrawal' => ['withdrawal'], 'ai token' => ['ai token'],
            'authenticator set-up' => ['authenticator set-up'], 'passkey registration' => ['passkey registration'],
        ];
    }

    #[DataProvider('saves')]
    public function test_the_transaction_that_claims_locks_the_member_first(string $save): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite compiles no FOR UPDATE.');
        }
        Notification::fake();
        Member::factory()->create();
        $member = Member::factory()->create();
        $this->logInMember($member);
        [$uri, $form] = match ($save) {
            'email change' => ['/member/config/email', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange), 'new_email' => 'new@example.com']],
            'password change' => ['/member/config/password', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange), 'password' => 'a-fresh-password', 'password_confirmation' => 'a-fresh-password']],
            'withdrawal' => ['/member/config/withdrawal', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::Withdrawal), 'confirm' => '1']],
            'ai token' => (function () use ($member): array {
                $ai = Member::factory()->aiAccount($member)->create();

                return ["/member/config/ai/{$ai->getKey()}/tokens", ['reauth_grant' => $this->grantFor($member, ReauthPurpose::AiToken, null, (string) $ai->getKey())]];
            })(),
            'authenticator set-up' => (function (): array {
                $check = $this->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])->assertCreated();

                return ['/member/config/mfa/confirm', ['reauth_grant' => $check->json('grant'), 'code' => app(Google2FA::class)->getCurrentOtp((string) $check->json('secret'))]];
            })(),
            'passkey registration' => (function (): array {
                $check = $this->postJson('/member/reauth/passkey-add', ['current_password' => 'password'])->assertCreated();

                return ['/member/config/passkeys', ['reauth_grant' => $check->json('grant'), 'credential' => FakeAuthenticator::forApp()->attest((array) $check->json('options'))]];
            })(),
        };

        $baseline = DB::transactionLevel();
        $transactions = [];
        Event::listen(TransactionBeginning::class, function () use ($baseline, &$transactions): void {
            if (DB::transactionLevel() === $baseline + 1) {
                $transactions[] = [];
            }
        });
        DB::beforeExecuting(function (string $sql) use ($baseline, &$transactions): void {
            if (DB::transactionLevel() > $baseline && $transactions !== []) {
                $transactions[array_key_last($transactions)][] = $sql;
            }
        });

        $this->post($uri, $form)->assertSessionHasNoErrors();

        $claiming = array_values(array_filter($transactions, fn (array $statements): bool => preg_grep('/^update [`"]reauth_grants[`"] set [`"]used_at[`"]/i', $statements) !== []));
        $this->assertCount(1, $claiming);
        $this->assertMatchesRegularExpression('/^select .* from [`"]members[`"] where .* for update$/i', $claiming[0][0]);
    }

    /** @return array<string, array{string}> */
    public static function targetBound(): array
    {
        return ['passkey removal' => ['passkey removal'], 'ai account deletion' => ['ai account deletion']];
    }

    #[DataProvider('targetBound')]
    public function test_the_transaction_that_checks_a_target_bound_operation_locks_the_member_before_the_target(string $operation): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite compiles no FOR UPDATE.');
        }
        Notification::fake();
        Member::factory()->create();
        $member = Member::factory()->create();
        $this->logInMember($member);
        [$uri, $method, $written] = match ($operation) {
            'passkey removal' => (function () use ($member): array {
                $passkey = $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
                PasskeyProof::issue(app('session.store'), $member, ReauthPurpose::PasskeyRemove, (string) $passkey->getKey());

                return ["/member/config/passkeys/{$passkey->getKey()}", 'delete', '/^delete from [`"]passkeys[`"]/i'];
            })(),
            'ai account deletion' => (function () use ($member): array {
                $ai = Member::factory()->aiAccount($member)->create();

                return ["/member/config/ai/{$ai->getKey()}/delete", 'post', '/^update [`"]members[`"] set [`"]withdrawal_started_at[`"]/i'];
            })(),
        };
        $form = $operation === 'ai account deletion' ? ['current_password' => 'password'] : [];

        $baseline = DB::transactionLevel();
        $transactions = [];
        Event::listen(TransactionBeginning::class, function () use ($baseline, &$transactions): void {
            if (DB::transactionLevel() === $baseline + 1) {
                $transactions[] = [];
            }
        });
        DB::beforeExecuting(function (string $sql, array $bindings) use ($baseline, &$transactions): void {
            if (DB::transactionLevel() > $baseline && $transactions !== []) {
                $transactions[array_key_last($transactions)][] = [$sql, $bindings];
            }
        });

        $this->{$method}($uri, $form)->assertSessionHasNoErrors()->assertRedirect();

        $writing = array_values(array_filter($transactions, fn (array $statements): bool => preg_grep($written, array_column($statements, 0)) !== []));
        $this->assertCount(1, $writing);
        $this->assertMatchesRegularExpression('/^select .* from [`"]members[`"] where .* for update$/i', $writing[0][0][0]);
        $this->assertEquals([$member->getKey()], $writing[0][0][1]);
        $this->assertMatchesRegularExpression('/ for update$/i', $writing[0][1][0]);
    }
}
