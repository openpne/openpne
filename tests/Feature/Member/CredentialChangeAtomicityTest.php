<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Models\EmailChangeRequest;
use App\Models\Member;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CredentialChangeAtomicityTest extends TestCase
{
    use RefreshDatabase;

    private bool $failing = false;

    /** @var array<int, string> the seeded OAuth access token id per member */
    private array $accessTokenIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    /** @return array<string, array{string, string}> */
    public static function revocationSteps(): array
    {
        return [
            'pending email change' => ['email_change_requests', 'owner'],
            'AI account personal token' => ['personal_access_tokens', 'aiAccount'],
            'AI account refresh token' => ['oauth_refresh_tokens', 'aiAccount'],
            'AI account auth code' => ['oauth_auth_codes', 'aiAccount'],
            'AI account OAuth grant' => ['oauth_access_tokens', 'aiAccount'],
            'own refresh token' => ['oauth_refresh_tokens', 'owner'],
            'own auth code' => ['oauth_auth_codes', 'owner'],
            'own OAuth grant' => ['oauth_access_tokens', 'owner'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function resetSteps(): array
    {
        return self::revocationSteps() + ['session rows' => ['sessions', 'owner']];
    }

    #[DataProvider('revocationSteps')]
    public function test_a_failed_revocation_leaves_the_password_change_undone(string $table, string $whose): void
    {
        [$owner, $aiAccount] = $this->memberWithFootholds();
        $this->failOnDelete($table, $whose === 'owner' ? $owner : $aiAccount);

        $this->actingAs($owner)->post('/member/config/password', [
            'current_password' => 'password',
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertStatus(500);

        $this->assertFootholdsIntact($owner, $aiAccount);

        // Nothing committed, so the same old password goes through on the retry.
        $this->failing = false;
        $this->post('/member/config/password', [
            'current_password' => 'password',
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertRedirect();
        $this->assertTrue(Hash::check('a-fresh-strong-password', (string) $owner->fresh()->password));
        $this->assertSame(0, $aiAccount->tokens()->count() + $this->oauthRows($owner) + $this->oauthRows($aiAccount));
        $this->assertSame(0, EmailChangeRequest::where('member_id', $owner->getKey())->count());
    }

    public function test_an_email_change_request_landing_after_the_transaction_is_voided(): void
    {
        $member = Member::factory()->create();
        // Stands in for a request that re-authenticated with the old password and waited out the lock until the commit.
        $landed = false;
        DB::listen(function (QueryExecuted $query) use (&$landed, $member): void {
            if (! $landed && preg_match('/^delete from [`"]?email_change_requests[`"]?\s/i', $query->sql) === 1) {
                $landed = true;
                DB::afterCommit(fn () => EmailChangeRequest::create([
                    'member_id' => $member->getKey(), 'new_email' => 'late@example.com',
                    'token' => hash('sha256', Str::random(40)), 'created_at' => now(),
                ]));
            }
        });

        $this->actingAs($member)->post('/member/config/password', [
            'current_password' => 'password',
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertRedirect();

        $this->assertTrue($landed);
        $this->assertSame(0, EmailChangeRequest::where('member_id', $member->getKey())->count());
    }

    #[DataProvider('resetSteps')]
    public function test_a_failed_revocation_leaves_the_password_reset_undone(string $table, string $whose): void
    {
        config()->set('session.driver', 'database');
        [$owner, $aiAccount] = $this->memberWithFootholds();
        DB::table('sessions')->insert([
            'id' => 'other-device-session', 'user_id' => $owner->getKey(),
            'ip_address' => '127.0.0.1', 'user_agent' => 'agent', 'payload' => 'x', 'last_activity' => now()->getTimestamp(),
        ]);
        $token = Password::broker('members')->createToken($owner);
        $this->failOnDelete($table, $whose === 'owner' ? $owner : $aiAccount);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $owner->email,
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertStatus(500);

        $this->assertFootholdsIntact($owner, $aiAccount);
        $this->assertDatabaseHas('sessions', ['id' => 'other-device-session']);
    }

    public function test_a_failed_session_purge_leaves_the_email_change_unconfirmed(): void
    {
        config()->set('session.driver', 'database');
        $member = Member::factory()->create();
        $oldEmail = $member->email;
        DB::table('sessions')->insert([
            'id' => 'other-device-session', 'user_id' => $member->getKey(),
            'ip_address' => '127.0.0.1', 'user_agent' => 'agent', 'payload' => 'x', 'last_activity' => now()->getTimestamp(),
        ]);
        $raw = str_repeat('f', 40);
        EmailChangeRequest::create([
            'member_id' => $member->getKey(), 'new_email' => 'confirmed@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);
        $this->failOnDelete('sessions', $member);

        $this->post('/member/config/email/confirm/'.$raw)->assertStatus(500);

        $this->assertSame($oldEmail, $member->fresh()->email);
        $this->assertSame(1, EmailChangeRequest::where('member_id', $member->getKey())->count());
        $this->assertDatabaseHas('sessions', ['id' => 'other-device-session']);
    }

    public function test_an_address_claimed_at_the_swap_still_voids_the_pending_change(): void
    {
        $member = Member::factory()->create();
        $oldEmail = $member->email;
        $raw = str_repeat('g', 40);
        EmailChangeRequest::create([
            'member_id' => $member->getKey(), 'new_email' => 'raced@example.com',
            'token' => hash('sha256', $raw), 'created_at' => now(),
        ]);
        // Claims the address between the controller's availability check and the swap.
        $claimed = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$claimed): void {
            if (! $claimed && preg_match('/^update [`"]?members[`"]? set [`"]?email[`"]?/i', $query) === 1) {
                $claimed = true;
                Member::factory()->create(['email' => 'raced@example.com']);
            }
        });

        $this->post('/member/config/email/confirm/'.$raw)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('That email address is no longer available.'));

        $this->assertSame($oldEmail, $member->fresh()->email);
        $this->assertSame(0, EmailChangeRequest::where('member_id', $member->getKey())->count());
    }

    /** @return array{Member, Member} */
    private function memberWithFootholds(): array
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $aiAccount->createToken('mcp', ['mcp:read']);
        $this->grant($owner);
        $this->grant($aiAccount);
        EmailChangeRequest::create([
            'member_id' => $owner->getKey(), 'new_email' => 'pending@example.com',
            'token' => hash('sha256', Str::random(40)), 'created_at' => now(),
        ]);

        return [$owner, $aiAccount];
    }

    private function assertFootholdsIntact(Member $owner, Member $aiAccount): void
    {
        $this->assertTrue(Hash::check('password', (string) $owner->fresh()->password));
        $this->assertSame(1, $aiAccount->tokens()->count());
        $this->assertSame(3, $this->oauthRows($owner));
        $this->assertSame(3, $this->oauthRows($aiAccount));
        $this->assertSame(1, EmailChangeRequest::where('member_id', $owner->getKey())->count());
    }

    /** Raised before the statement runs, so no engine-specific trigger is needed (DDL would end the test's transaction on MySQL). */
    private function failOnDelete(string $table, Member $member): void
    {
        $this->failing = true;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($table, $member): void {
            if ($this->failing
                && preg_match('/^delete from [`"]?'.preg_quote($table, '/').'[`"]?\s/i', $query) === 1
                && in_array($member->getKey(), $bindings, false)) {
                throw new QueryException('testing', $query, $bindings, new PDOException('Injected failure.'));
            }
        });
    }

    private function grant(Member $member): void
    {
        $client = Client::factory()->asPublic()->create();
        $access = Passport::token()->forceFill([
            'id' => Str::random(80), 'user_id' => $member->getKey(), 'client_id' => $client->getKey(),
            'scopes' => ['mcp:use'], 'revoked' => false, 'expires_at' => now()->addHour(),
        ]);
        $access->save();
        $this->accessTokenIds[$member->getKey()] = $access->getKey();
        Passport::refreshToken()->forceFill([
            'id' => Str::random(80), 'access_token_id' => $access->getKey(), 'revoked' => false, 'expires_at' => now()->addDay(),
        ])->save();
        Passport::authCode()->forceFill([
            'id' => Str::random(80), 'user_id' => $member->getKey(), 'client_id' => $client->getKey(),
            'scopes' => json_encode(['mcp:use']), 'revoked' => false, 'expires_at' => now()->addMinutes(10),
        ])->save();
    }

    /** The refresh token is counted by its seeded access token id, so one orphaned by its access token's delete still counts. */
    private function oauthRows(Member $member): int
    {
        return Passport::token()->newQuery()->where('user_id', $member->getKey())->count()
            + Passport::authCode()->newQuery()->where('user_id', $member->getKey())->count()
            + Passport::refreshToken()->newQuery()->where('access_token_id', $this->accessTokenIds[$member->getKey()])->count();
    }
}
