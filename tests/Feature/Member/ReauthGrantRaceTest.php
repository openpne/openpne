<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\RequestEmailChange;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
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
            return $this->onSecondConnection(fn () => ReauthGrants::wasUsed($this->member, ReauthPurpose::EmailChange, $this->grant)) ? 'used' : 'refused';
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
