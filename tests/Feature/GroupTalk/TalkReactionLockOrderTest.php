<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTalk\TalkReactionSurface;
use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/**
 * The write is fired from inside the delete's transaction, on a second connection. What is pinned is the statement it
 * timed out on: the group row, before the message (docs/internals/group-talk.md, "One lock order").
 */
class TalkReactionLockOrderTest extends TestCase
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

    public function test_a_reaction_racing_a_message_delete_waits_at_the_group_and_a_later_one_is_refused(): void
    {
        $message = GroupMessage::factory()->create();
        $reactor = Member::factory()->create();
        $outcomes = null;

        GroupMessage::deleting(function () use (&$outcomes, $reactor, $message): void {
            $outcomes = [
                $this->raceReaction(AddReaction::class, $reactor, $message),
                $this->raceReaction(RemoveReaction::class, $reactor, $message),
            ];
        });

        app(DeleteGroupMessage::class)->purge($message);

        $this->assertWaitedOnTheGroup($outcomes);
        $this->assertSame('refused', $this->raceReaction(AddReaction::class, $reactor, $message));
        $this->assertDatabaseCount('reactions', 0);
    }

    public function test_a_reaction_racing_a_group_teardown_waits_at_the_group_and_a_later_one_is_refused(): void
    {
        $message = GroupMessage::factory()->create();
        $reactor = Member::factory()->create();
        $outcomes = null;

        Group::deleting(function () use (&$outcomes, $reactor, $message): void {
            $outcomes = [
                $this->raceReaction(AddReaction::class, $reactor, $message),
                $this->raceReaction(RemoveReaction::class, $reactor, $message),
            ];
        });

        app(DeleteGroup::class)->purge($message->group);

        $this->assertWaitedOnTheGroup($outcomes);
        $this->assertSame('refused', $this->raceReaction(AddReaction::class, $reactor, $message));
        $this->assertDatabaseCount('reactions', 0);
    }

    /** @param  list<string>|null  $outcomes */
    private function assertWaitedOnTheGroup(?array $outcomes): void
    {
        $this->assertNotNull($outcomes, 'the race was never run');
        foreach ($outcomes as $outcome) {
            $this->assertMatchesRegularExpression('/^waited:.*from `groups`.*for update/is', $outcome);
        }
    }

    /**
     * @param  class-string<AddReaction|RemoveReaction>  $action
     * @return string 'written' | 'refused' | 'waited:<the statement that timed out>'
     */
    private function raceReaction(string $action, Member $reactor, GroupMessage $message): string
    {
        return $this->onSecondConnection(function () use ($action, $reactor, $message): string {
            try {
                app($action)($reactor, $message, ReactionVocabulary::all()[0], new TalkReactionSurface);

                return 'written';
            } catch (QueryException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== self::LOCK_WAIT) {
                    throw $e;
                }

                return 'waited:'.$e->getSql();
            } catch (ReactionRefused) {
                return 'refused';
            }
        });
    }
}
