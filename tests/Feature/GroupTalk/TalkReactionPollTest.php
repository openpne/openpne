<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

class TalkReactionPollTest extends TalkReactionTestCase
{
    public function test_each_change_of_state_moves_the_version_forward(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);

        $this->react($member, $group, $message)->assertOk();
        $first = $this->seq($group);

        $this->react($member, $group, $message, $this->emoji(1))->assertOk();
        $second = $this->seq($group);

        $this->unreact($member, $group, $message)->assertOk();
        $third = $this->seq($group);

        $this->assertGreaterThan(0, $first);
        $this->assertGreaterThan($first, $second);
        $this->assertGreaterThan($second, $third);
        // The message carries the last version it was issued.
        $this->assertSame($third, (int) $message->fresh()->reactions_version);
    }

    public function test_a_poll_returns_the_messages_whose_reactions_changed(): void
    {
        $group = $this->group();
        $untouched = $this->message($group);
        $touched = $this->message($group);
        $member = $this->memberOf($group);

        $this->react($member, $group, $touched)->assertOk();

        $body = $this->poll($member, $group, 0)->assertOk()->json();

        $this->assertSame([$touched->getKey()], array_column($body['touched'], 'id'));
        $this->assertSame([['emoji' => $this->emoji(0), 'count' => 1, 'mine' => true]], $body['touched'][0]['reactions']);
        $this->assertSame($this->seq($group), $body['reactionsVersion']);
        $this->assertNotContains($untouched->getKey(), array_column($body['touched'], 'id'));

        // Nothing has changed since, so the same watermark comes back empty.
        $this->poll($member, $group, $body['reactionsVersion'])->assertJsonCount(0, 'touched');
    }

    public function test_more_touched_messages_than_a_page_are_collected_across_polls(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $total = GroupTalkMessages::PER_PAGE + 1;

        $ids = [];
        foreach (range(1, $total) as $ignored) {
            $message = $this->message($group);
            $ids[] = $message->getKey();
            $this->react($member, $group, $message)->assertOk();
        }

        $first = $this->poll($member, $group, 0)->assertOk()->json();
        $this->assertCount(GroupTalkMessages::PER_PAGE, $first['touched']);
        $this->assertLessThan($this->seq($group), $first['reactionsVersion']);

        $second = $this->poll($member, $group, $first['reactionsVersion'])->assertOk()->json();
        $this->assertCount(1, $second['touched']);
        $this->assertSame($this->seq($group), $second['reactionsVersion']);

        $this->assertSame($ids, [...array_column($first['touched'], 'id'), ...array_column($second['touched'], 'id')]);
    }

    public function test_repeated_changes_to_one_message_arrive_as_one_row(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);

        $this->react($member, $group, $message)->assertOk();
        $this->react($member, $group, $message, $this->emoji(1))->assertOk();
        $this->unreact($member, $group, $message)->assertOk();

        $body = $this->poll($member, $group, 0)->assertOk()->json();

        $this->assertCount(1, $body['touched']);
        $this->assertSame([['emoji' => $this->emoji(1), 'count' => 1, 'mine' => true]], $body['touched'][0]['reactions']);
    }

    /** A client that does not speak the protocol — a tab from before this shipped, or the DM poll. */
    public function test_a_poll_without_a_watermark_answers_the_shape_it_always_did(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);
        $this->react($member, $group, $message)->assertOk();

        $this->actingAs($member)
            ->getJson("/groups/{$group->getKey()}/talk/messages")
            ->assertOk()
            ->assertJsonMissingPath('touched')
            ->assertJsonMissingPath('reactionsVersion');
    }

    public function test_a_malformed_watermark_is_read_as_none(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);

        $this->actingAs($member)
            ->getJson("/groups/{$group->getKey()}/talk/messages?reactionsAfter=soon")
            ->assertOk()
            ->assertJsonMissingPath('touched');
    }

    public function test_the_page_ships_a_watermark_the_next_poll_can_continue_from(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);
        $this->react($member, $group, $message)->assertOk();

        $rendered = $this->actingAs($member)
            ->get("/groups/{$group->getKey()}/talk")
            ->assertOk()
            ->viewData('page')['props']['reactionsVersion'];

        $this->assertSame($this->seq($group), $rendered);
        $this->poll($member, $group, $rendered)->assertJsonCount(0, 'touched');

        $this->react($this->memberOf($group), $group, $message)->assertOk();

        $this->poll($member, $group, $rendered)
            ->assertJsonCount(1, 'touched')
            ->assertJsonPath('touched.0.reactions.0.count', 2);
    }

    public function test_a_reaction_landing_while_the_page_renders_reaches_the_first_poll(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);
        $other = $this->memberOf($group);
        $this->app->bind(ReactionAggregates::class, fn () => new class($message, $other) extends ReactionAggregates
        {
            public function __construct(private GroupMessage $message, private Member $other) {}

            public function __invoke(?Member $viewer, string $reactable, array $ids): array
            {
                $read = parent::__invoke($viewer, $reactable, $ids);
                DB::table('reactions')->insert(['reactable_type' => $this->message->getMorphClass(), 'reactable_id' => $this->message->getKey(), 'member_id' => $this->other->getKey(), 'emoji' => ReactionVocabulary::all()[0], 'created_at' => now()]);
                TalkReactionVersion::bump($this->message);

                return $read;
            }
        });

        $rendered = $this->actingAs($member)->get("/groups/{$group->getKey()}/talk")->assertOk()->viewData('page')['props'];
        $this->app->offsetUnset(ReactionAggregates::class);

        $this->assertSame([], $rendered['page']['messages'][0]['reactions']);
        $this->poll($member, $group, $rendered['reactionsVersion'])
            ->assertJsonCount(1, 'touched')
            ->assertJsonPath('touched.0.reactions.0.count', 1);
    }

    public function test_the_page_ships_the_vocabulary(): void
    {
        $group = $this->group();

        $this->actingAs($this->memberOf($group))
            ->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page->where('reactionVocabulary.0.emoji', $this->emoji(0)));
    }

    public function test_switched_off_the_version_goes_on_and_no_row_carries_a_reaction(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $member = $this->memberOf($group);
        $this->react($member, $group, $message)->assertOk();
        $this->assertGreaterThan(0, $this->seq($group));

        $this->setSnsSetting(Feature::Reactions->settingKey(), false);

        $this->actingAs($member)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page
                ->where('reactionsVersion', $this->seq($group))
                ->where('reactionVocabulary', [])
                ->where('page.messages.0.reactions', [])
                ->etc());
        $body = $this->poll($member, $group, 0)->assertOk()->json();
        $this->assertSame([$message->getKey()], array_column($body['touched'], 'id'));
        $this->assertSame([], $body['touched'][0]['reactions']);
        $this->assertSame($this->seq($group), $body['reactionsVersion']);
        $this->assertSame([], $body['messages'][0]['reactions']);

        // Back on, the page hands out the version again and a poll from it reads deltas as before.
        $this->setSnsSetting(Feature::Reactions->settingKey(), true);
        $this->actingAs($member)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page->where('reactionsVersion', $this->seq($group))->etc());
        $this->assertSame([$message->getKey()], array_column($this->poll($member, $group, 0)->json('touched'), 'id'));
    }

    public function test_reacting_moves_no_unread_count(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $reader = $this->memberOf($group);
        $reactor = $this->memberOf($group);

        $before = $this->unreadState($reader, $group);

        $this->react($reactor, $group, $message)->assertOk();
        $this->unreact($reactor, $group, $message)->assertOk();

        $this->assertSame($before, $this->unreadState($reader, $group));
    }

    /** @return array{counts: array<string, mixed>, snapshot: mixed} */
    private function unreadState(Member $reader, Group $group): array
    {
        return [
            'counts' => $this->actingAs($reader)->getJson('/unread-counts')->assertOk()->json('unread'),
            'snapshot' => $this->actingAs($reader)
                ->get("/groups/{$group->getKey()}/talk")
                ->viewData('page')['props']['talkUnreadSnapshot'],
        ];
    }

    private function poll(Member $member, Group $group, int $after): TestResponse
    {
        return $this->actingAs($member)->getJson("/groups/{$group->getKey()}/talk/messages?reactionsAfter={$after}");
    }
}
