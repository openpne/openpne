<?php

namespace Tests\Feature\Auth;

use App\Features\Auth\PasskeyChallenge;
use App\Models\Member;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/**
 * The ban is written on a second connection from inside the proof. A lock wait there is caught and
 * reported, since letting it escape would roll the proof back and pass.
 */
class PasskeyChallengeLockTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    private const LOCK_WAIT = 1205;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_a_ban_written_during_the_proof_waits_for_it(): void
    {
        $member = Member::factory()->create();
        $member->passkeys()->create(['name' => 'key', 'credential_id' => Str::random(16), 'credential' => []]);
        $session = $this->app['session.store'];
        app(PasskeyChallenge::class)->start($session, $member);

        $outcome = null;
        $proved = app(PasskeyChallenge::class)->confirm($session, function () use ($member, &$outcome): void {
            $outcome = $this->onSecondConnection(function () use ($member): string {
                try {
                    DB::table('members')->where('id', $member->getKey())->update(['is_login_rejected' => true]);

                    return 'done';
                } catch (QueryException $e) {
                    if ((int) ($e->errorInfo[1] ?? 0) !== self::LOCK_WAIT) {
                        throw $e;
                    }

                    return 'waited';
                }
            });
        });

        $this->assertSame('waited', $outcome);
        $this->assertTrue($member->is($proved));
        $this->assertTrue($session->has(PasskeyChallenge::SLOT));
    }
}
