<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\IssueReauthGrant;
use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthStale;
use App\Features\Member\Actions\RequestEmailChange;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Models\ReauthEnding;
use App\Models\ReauthGrant;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

/**
 * The second save of the same grant is fired from inside the first one's transaction, right after
 * its claim, on a second connection: the resubmit that a missing lock would let through twice.
 */
class ReauthGrantRaceTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    private const LOCK_WAIT = 1205;

    private Member $member;

    private Session $session;

    private string $grant;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
        Notification::fake();
        Auth::shouldUse('member');
        $this->member = Member::factory()->create();
        Auth::guard('member')->login($this->member);
        $this->session = $this->app['session.store'];
        $this->grant = $this->grantFor($this->member, ReauthPurpose::EmailChange);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    /** Runs once, inside the first save, after the statement that matches `$after`. */
    private function during(string $after, callable $then): void
    {
        $fired = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$fired, $after, $then): void {
            if (! $fired && $query->connectionName !== self::SECOND && preg_match($after, $query->sql) === 1) {
                $fired = true;
                $then();
            }
        });
    }

    private function save(string $email): void
    {
        app(RequestEmailChange::class)($this->member, $email, $this->session, $this->grant);
    }

    private function raceSave(): string
    {
        try {
            $this->onSecondConnection(fn () => $this->save('second@example.com'));

            return 'saved';
        } catch (ReauthGrantRefused) {
            return $this->onSecondConnection(fn () => ReauthGrants::wasUsed($this->session, $this->member, ReauthPurpose::EmailChange, null, $this->grant)) ? 'used' : 'refused';
        } catch (QueryException $e) {
            return ($e->errorInfo[1] ?? null) === self::LOCK_WAIT ? 'waited:'.$e->getSql() : throw $e;
        }
    }

    private function assertWaitedOnTheMember(?string $outcome): void
    {
        $this->assertNotNull($outcome);
        $this->assertStringStartsWith('waited:', $outcome, "the second save did not wait ({$outcome})");
        $this->assertMatchesRegularExpression('/from `members`.*for update/is', substr($outcome, strlen('waited:')), "waited on the wrong statement: {$outcome}");
    }

    public function test_a_resubmit_racing_the_save_waits_at_the_member_and_then_finds_the_grant_used(): void
    {
        $outcome = null;
        $this->during('/^update `reauth_grants`/i', function () use (&$outcome): void {
            $outcome = $this->raceSave();
        });

        $this->save('first@example.com');

        $this->assertWaitedOnTheMember($outcome);
        $this->assertSame('used', $this->raceSave());
        $this->assertSame(['first@example.com'], EmailChangeRequest::pluck('new_email')->all());
    }

    public function test_a_save_a_deadlock_rolled_back_is_run_again(): void
    {
        $attempts = 0;
        DB::beforeExecuting(function (string $sql, array $bindings) use (&$attempts): void {
            if (str_starts_with($sql, 'insert into `email_change_requests`') && ++$attempts === 1) {
                throw new QueryException(DB::getDefaultConnection(), $sql, $bindings, new RuntimeException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        $this->save('new@example.com');

        $this->assertSame(2, $attempts);
        $this->assertSame(['new@example.com'], EmailChangeRequest::pluck('new_email')->all());
        $this->assertSame('used', $this->raceSave());
    }

    public function test_a_first_passkey_a_deadlock_rolled_back_is_registered_again(): void
    {
        $authenticator = FakeAuthenticator::forApp();
        $reply = $this->logInMember($this->member)->postJson('/member/reauth/passkey-add', ['current_password' => 'password'])->assertCreated();
        $attempts = 0;
        // On the registration's last write, so that everything before it is rolled back and done again.
        DB::beforeExecuting(function (string $sql, array $bindings) use (&$attempts): void {
            if (str_starts_with($sql, 'insert into `second_factor_undos`') && ++$attempts === 1) {
                throw new QueryException(DB::getDefaultConnection(), $sql, $bindings, new RuntimeException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        $this->postJson('/member/config/passkeys', ['credential' => $authenticator->attest((array) $reply->json('options')), 'reauth_grant' => $reply->json('grant')])->assertOk();

        $this->assertSame(2, $attempts);
        $this->assertSame([$authenticator->credentialId()], $this->member->passkeys()->pluck('credential_id')->all());
        $this->assertNotSame([], $this->member->fresh()->recoveryCodes());
        // The session that registered it keeps its login, at the generation that was committed.
        $this->get('/member/config/passkeys')->assertRedirect('/member/config/recovery-codes');
    }

    public function test_another_members_identity_check_is_not_held_up_by_a_grant_being_issued(): void
    {
        [$first, $second] = Member::factory()->count(2)->create()->all();
        $issued = null;
        $this->during('/^insert into `reauth_grants`/i', function () use (&$issued, $second): void {
            try {
                $issued = $this->onSecondConnection(fn () => DB::transaction(fn () => $this->grantFor($second, ReauthPurpose::EmailChange, $this->loginSession())));
            } catch (QueryException $e) {
                $issued = ($e->errorInfo[1] ?? null) === self::LOCK_WAIT ? 'waited:'.$e->getSql() : throw $e;
            }
        });

        DB::transaction(fn () => $this->grantFor($first, ReauthPurpose::EmailChange, $this->loginSession()));

        $this->assertIsString($issued);
        $this->assertStringStartsNotWith('waited:', $issued, "the second member's issue waited ({$issued})");
        $this->assertSame(2, ReauthGrant::whereIn('member_id', [$first->getKey(), $second->getKey()])->count());
    }

    public function test_another_members_logout_racing_an_identity_check_waits_before_it_touches_any_grant(): void
    {
        $other = Member::factory()->create();
        $otherLogin = bin2hex(random_bytes(16));
        $second = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$second): void {
            if ($query->connectionName === self::SECOND) {
                $second[] = $query->sql;
            }
        });
        $outcome = null;
        $end = fn () => $this->onSecondConnection(fn () => ReauthLogin::end($other->getKey(), $otherLogin, now()->getTimestamp()));
        $this->during('/from `reauth_endings`.*lock in share mode/is', function () use (&$outcome, $end): void {
            try {
                $end();
                $outcome = 'ended';
            } catch (QueryException $e) {
                $outcome = ($e->errorInfo[1] ?? null) === self::LOCK_WAIT ? 'waited:'.$e->getSql() : throw $e;
            }
        });

        app(IssueReauthGrant::class)->withPassword($this->session, $this->member, ReauthPurpose::EmailChange, null, ReauthProof::password('password', false, false, null, null));

        // Waiting at the endings while holding a grant's gap is the deadlock with the issue's own insert.
        $this->assertNotNull($outcome);
        $this->assertMatchesRegularExpression('/^waited:insert ignore into `reauth_endings`/i', $outcome);
        $this->assertSame([], preg_grep('/`reauth_grants`/', $second));
        $end();
        $this->assertTrue(ReauthEnding::whereKey(ReauthLogin::digest($otherLogin))->exists());
    }

    private function loginSession(): Session
    {
        return new Store('test', new ArraySessionHandler(10));
    }

    /** The second start commits after the first read the member and before it locks the row, so only the locked check sees the version move. */
    public function test_two_set_up_starts_drawn_at_one_version_rotate_the_secret_once(): void
    {
        $second = null;
        DB::beforeExecuting(function (string $sql) use (&$second): void {
            if ($second === null && preg_match('/from `members`.*for update/is', $sql) === 1) {
                $second = $this->onSecondConnection(fn () => $this->startSetUp(Member::findOrFail($this->member->getKey())));
            }
        });

        try {
            $this->startSetUp($this->member);
            $this->fail('the start drawn at the same version rotated the secret again');
        } catch (ReauthStale) {
        }

        $this->assertIsArray($second);
        $fresh = $this->member->fresh();
        $this->assertSame(1, $fresh->mfa_setup_version);
        $this->assertSame($second['secret'], decrypt($fresh->two_factor_secret));
    }

    /** @return array<string, mixed> */
    private function startSetUp(Member $viewer): array
    {
        $binding = ReauthPurpose::MfaSetup->grantBinding('0');
        app(IssueReauthGrant::class)->withPassword($this->session, $viewer, ReauthPurpose::MfaSetup, '0', ReauthProof::password('password', false, false, null, null), $binding);

        return $binding?->payload() ?? [];
    }

    public function test_a_save_that_rolls_back_after_its_claim_leaves_the_grant_to_the_waiting_one(): void
    {
        $outcome = null;
        $this->during('/^insert into `email_change_requests`/i', function () use (&$outcome): void {
            $outcome = $this->raceSave();

            throw new RuntimeException('the write failed');
        });

        try {
            $this->save('first@example.com');
            $this->fail('the first save did not fail');
        } catch (RuntimeException $e) {
            $this->assertSame('the write failed', $e->getMessage());
        }

        $this->assertWaitedOnTheMember($outcome);
        $this->assertSame(0, EmailChangeRequest::count());
        $this->assertSame('saved', $this->raceSave());
        $this->assertSame(['second@example.com'], EmailChangeRequest::pluck('new_email')->all());
    }
}
