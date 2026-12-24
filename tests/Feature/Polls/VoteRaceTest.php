<?php

declare(strict_types=1);

namespace Tests\Feature\Polls;

use App\Features\Polls\Actions\CastVote;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Models\Diary;
use App\Models\Member;
use App\Models\Poll;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

class VoteRaceTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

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

    private function poll(): Poll
    {
        $diary = Diary::factory()->create();
        CreatePoll::in($diary, new PollDraft('Which day?', ['Sat', 'Sun']));

        return Poll::query()->with('options', 'pollable')->sole();
    }

    /** Runs $meanwhile once, after the vote's transaction has read and before it holds the poll. */
    private function inside(Closure $meanwhile): void
    {
        $ran = false;
        DB::listen(function (QueryExecuted $query) use (&$ran, $meanwhile): void {
            if (! $ran && $query->connection->transactionLevel() > 0 && $query->connectionName !== self::SECOND) {
                $ran = true;
                $this->onSecondConnection($meanwhile);
            }
        });
    }

    public function test_a_poll_ended_while_a_vote_was_on_its_way_takes_no_vote(): void
    {
        [$poll, $member] = [$this->poll(), Member::factory()->create()];
        $this->inside(fn () => Poll::query()->whereKey($poll->getKey())->update(['closed_at' => now()]));

        $this->assertFalse(app(CastVote::class)($member, $poll, $poll->options[0]->getKey(), true));
        $this->assertDatabaseCount('poll_votes', 0);
    }

    public function test_two_presses_of_one_member_leave_one_choice(): void
    {
        [$poll, $member] = [$this->poll(), Member::factory()->create()];
        [$sat, $sun] = $poll->options->modelKeys();
        $this->inside(fn () => app(CastVote::class)($member, $poll, $sun, true));

        app(CastVote::class)($member, $poll, $sat, true);

        $this->assertSame([$sat], DB::table('poll_votes')->pluck('poll_option_id')->map(intval(...))->all());
    }
}
