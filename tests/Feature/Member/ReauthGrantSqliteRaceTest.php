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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * The same race as ReauthGrantRaceTest on a SQLite file with two connections, so it holds on every
 * lane: the second save cannot begin while the first one's transaction is open.
 */
class ReauthGrantSqliteRaceTest extends TestCase
{
    private const FIRST = 'grant_race';

    private const SECOND = 'grant_race_second';

    private string $dir;

    private Member $member;

    private Session $session;

    private string $grant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/openpne-grant-race-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->dir);
        touch($this->dir.'/site.sqlite');
        foreach ([self::FIRST => null, self::SECOND => 50] as $name => $busyTimeout) {
            config(["database.connections.{$name}" => [
                'driver' => 'sqlite',
                'database' => $this->dir.'/site.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => true,
                'busy_timeout' => $busyTimeout,
                'journal_mode' => 'wal',
                'synchronous' => null,
                'transaction_mode' => config('database.connections.sqlite.transaction_mode'),
            ]]);
        }
        $this->artisan('migrate', ['--database' => self::FIRST, '--force' => true])->assertSuccessful();
        DB::setDefaultConnection(self::FIRST);

        Notification::fake();
        Auth::shouldUse('member');
        $this->member = Member::factory()->create();
        Auth::guard('member')->login($this->member);
        $this->session = $this->app['session.store'];
        $this->grant = $this->grantFor($this->member, ReauthPurpose::EmailChange);
    }

    protected function tearDown(): void
    {
        DB::purge(self::FIRST);
        DB::purge(self::SECOND);
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    private function save(string $email): void
    {
        app(RequestEmailChange::class)($this->member, $email, $this->session, $this->grant);
    }

    private function raceSave(): string
    {
        DB::setDefaultConnection(self::SECOND);
        try {
            $this->save('second@example.com');

            return 'saved';
        } catch (ReauthGrantRefused) {
            return ReauthGrants::wasUsed($this->session, $this->member, ReauthPurpose::EmailChange, null, $this->grant) ? 'used' : 'refused';
        } catch (PDOException $e) {
            return str_contains($e->getMessage(), 'database is locked') ? 'busy' : throw $e;
        } finally {
            DB::setDefaultConnection(self::FIRST);
        }
    }

    private function during(string $after, callable $then): void
    {
        $fired = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$fired, $after, $then): void {
            if (! $fired && $query->connectionName === self::FIRST && preg_match($after, $query->sql) === 1) {
                $fired = true;
                $then();
            }
        });
    }

    public function test_a_resubmit_racing_the_save_cannot_begin_and_then_finds_the_grant_used(): void
    {
        $outcome = null;
        $this->during('/^update "reauth_grants"/i', function () use (&$outcome): void {
            $outcome = $this->raceSave();
        });

        $this->save('first@example.com');

        $this->assertSame('busy', $outcome);
        $this->assertSame('used', $this->raceSave());
        $this->assertSame(['first@example.com'], EmailChangeRequest::pluck('new_email')->all());
    }

    public function test_a_save_that_rolls_back_after_its_claim_leaves_the_grant_for_a_retry(): void
    {
        $outcome = null;
        $this->during('/^insert into "email_change_requests"/i', function () use (&$outcome): void {
            $outcome = $this->raceSave();

            throw new RuntimeException('the write failed');
        });

        try {
            $this->save('first@example.com');
            $this->fail('the first save did not fail');
        } catch (RuntimeException $e) {
            $this->assertSame('the write failed', $e->getMessage());
        }

        $this->assertSame('busy', $outcome);
        $this->assertSame('saved', $this->raceSave());
        $this->assertSame(['second@example.com'], EmailChangeRequest::pluck('new_email')->all());
    }
}
