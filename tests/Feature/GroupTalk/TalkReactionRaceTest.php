<?php

namespace Tests\Feature\GroupTalk;

use App\Features\Post\Actions\DeletePost;
use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Post;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The races are single-connection here: the gate is simulated by handing the action a model whose
 * row has already been deleted, which is what a lost race leaves it holding.
 */
class TalkReactionRaceTest extends TalkReactionTestCase
{
    public function test_reacting_to_a_message_deleted_since_the_gate_writes_nothing(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);

        DB::table('group_messages')->where('id', $message->getKey())->delete();

        $this->assertRefused(fn () => app(AddReaction::class)($member, $message, $this->emoji(0)));

        $this->assertDatabaseCount('reactions', 0);
        $this->assertSame(0, $this->seq($group), 'a write onto a deleted message moved the version');
    }

    public function test_reacting_in_a_group_deleted_since_the_gate_writes_nothing(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);

        DB::table('groups')->where('id', $group->getKey())->delete();

        $this->assertRefused(fn () => app(AddReaction::class)($member, $message, $this->emoji(0)));

        $this->assertDatabaseCount('reactions', 0);
    }

    public function test_removing_from_a_message_deleted_since_the_gate_is_refused(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);

        $this->react($member, $group, $message)->assertOk();
        $version = $this->seq($group);
        DB::table('group_messages')->where('id', $message->getKey())->delete();

        $this->assertRefused(fn () => app(RemoveReaction::class)($member, $message, $this->emoji(0)));

        $this->assertSame($version, $this->seq($group));
    }

    public function test_a_refused_write_answers_the_talks_404(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);

        $this->instance(AddReaction::class, new class extends AddReaction
        {
            public function __invoke(Member $member, Post $reactable, string $emoji): bool
            {
                throw new ReactionRefused;
            }
        });

        $this->react($member, $group, $message)->assertNotFound();
    }

    public function test_a_failed_purge_leaves_the_reactions_it_had_already_swept(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);

        $this->react($member, $group, $message)->assertOk();

        GroupMessage::deleting(function (): void {
            throw new RuntimeException('the delete failed after the sweep');
        });

        try {
            app(DeletePost::class)->purge($message);
            $this->fail('the purge did not fail');
        } catch (RuntimeException) {
            // The rollback is what is under test.
        }

        $this->assertDatabaseCount('group_messages', 1);
        $this->assertDatabaseCount('reactions', 1);
    }

    public function test_purging_a_message_that_is_already_gone_does_nothing(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $kept = $this->message($group);
        $member = $this->memberOf($group);

        $this->react($member, $group, $kept)->assertOk();
        DB::table('group_messages')->where('id', $message->getKey())->delete();

        app(DeletePost::class)->purge($message);

        $this->assertDatabaseCount('reactions', 1);
        $this->assertDatabaseCount('group_messages', 1);
    }

    private function assertRefused(callable $write): void
    {
        try {
            $write();
            $this->fail('the write was not refused');
        } catch (ReactionRefused) {
        }
    }
}
