<?php

declare(strict_types=1);

namespace Tests\Feature\Friend;

use App\Features\Friend\Actions\SendFriendRequest;
use App\Features\Friend\FriendRequestLock;
use App\Models\Member;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/** Two requests at once: the same two members take turns, others do not wait. */
class FriendRequestLockTest extends TestCase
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
        Notification::fake();
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_the_same_two_members_take_turns_before_any_request_exists(): void
    {
        [$a, $b] = Member::factory()->count(2)->create()->all();

        DB::transaction(function () use ($a, $b): void {
            FriendRequestLock::acquire($a, $b);

            $error = null;
            try {
                $this->onSecondConnection(fn () => DB::transaction(fn () => FriendRequestLock::acquire($b, $a)));
            } catch (QueryException $e) {
                $error = $e;
            }
            $this->assertSame(self::LOCK_WAIT, (int) ($error?->errorInfo[1] ?? 0), 'the second connection did not wait');
        });
    }

    public function test_a_request_between_two_other_members_does_not_wait(): void
    {
        [$a, $b, $c, $d] = Member::factory()->count(4)->create()->all();

        DB::transaction(function () use ($a, $b, $c, $d): void {
            app(SendFriendRequest::class)($a, $b);
            $this->onSecondConnection(fn () => app(SendFriendRequest::class)($c, $d));
        });

        $this->assertTrue($b->hasPendingRequestFrom($a));
        $this->assertTrue($d->hasPendingRequestFrom($c));
    }
}
