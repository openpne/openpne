<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Reactions\ReactionVocabulary;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListDiaryCommentsTool;
use App\Mcp\Tools\ListTopicCommentsTool;
use App\Mcp\Tools\ReadDiaryTool;
use App\Mcp\Tools\ReadEventTool;
use App\Mcp\Tools\ReadTopicTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\SiteReaction;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

class PostReactionsTest extends McpTestCase
{
    private Member $viewer;

    /** @var array<string, array{Model, Model}> */
    private array $posts;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Reactions, Feature::GroupEvent] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $group = $this->group();
        $this->viewer = $this->memberOf($group);
        Sanctum::actingAs($this->viewer, [McpAbilities::READ]);

        $old = ['created_at' => now()->subMinutes(5)];
        $diary = Diary::factory()->create(['visibility' => Visibility::Members, ...$old]);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), ...$old]);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), ...$old]);
        $this->posts = [
            'diary' => [$diary, DiaryComment::factory()->create(['diary_id' => $diary->getKey(), ...$old])],
            'topic' => [$topic, GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), ...$old])],
            'event' => [$event, GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), ...$old])],
        ];
    }

    private function react(Model $post, Member $member, string $emoji): void
    {
        DB::table('reactions')->insert([
            'reactable_type' => $post->getMorphClass(), 'reactable_id' => $post->getKey(),
            'member_id' => $member->getKey(), 'emoji' => $emoji, 'created_at' => now(),
        ]);
    }

    private function structured(string $tool, array $arguments = []): array
    {
        OpenPneServer::tool($tool, $arguments)
            ->assertOk()
            ->assertStructuredContent(function ($json) use (&$content) {
                $content = $json->toArray();
                $json->etc();
            });

        return $content;
    }

    /** @return array<string, array{list<array<string, mixed>>, list<array<string, mixed>>}> what each post and its comment carry */
    private function read(): array
    {
        return array_map(
            fn (array $post): array => [$post['reactions'], $post['comments'][0]['reactions']],
            [
                'diary' => $this->structured(ReadDiaryTool::class, ['diary_id' => $this->posts['diary'][0]->getKey()])['diary'],
                'topic' => $this->structured(ReadTopicTool::class, ['topic_id' => $this->posts['topic'][0]->getKey()])['topic'],
                'event' => $this->structured(ReadEventTool::class, ['event_id' => $this->posts['event'][0]->getKey()])['event'],
            ],
        );
    }

    public function test_each_post_and_each_comment_carry_their_own(): void
    {
        $emoji = ReactionVocabulary::all();
        $chip = fn (int $n, int $count, bool $mine): array => ['emoji' => $emoji[$n], 'count' => $count, 'mine' => $mine];
        $expected = [];
        // A different one on each, so a chip row handed to the wrong post shows.
        foreach (array_values($this->posts) as $i => [$post, $comment]) {
            $this->react($post, Member::factory()->create(), $emoji[$i]);
            $this->react($post, $this->viewer, $emoji[$i]);
            $this->react($comment, Member::factory()->create(), $emoji[$i + 3]);
            $expected[] = [[$chip($i, 2, true)], [$chip($i + 3, 1, false)]];
        }

        $this->assertSame(array_combine(array_keys($this->posts), $expected), $this->read());
        $this->assertSame($expected[0][1], $this->structured(ListDiaryCommentsTool::class)['comments'][0]['reactions']);
        $this->assertSame($expected[1][1], $this->structured(ListTopicCommentsTool::class)['comments'][0]['reactions']);
    }

    public function test_a_word_of_the_site_is_told_by_its_name(): void
    {
        $word = SiteReaction::factory()->create(['name' => 'Well done']);
        $this->react($this->posts['diary'][0], $this->viewer, $word->token());

        $this->assertSame('Well done', $this->read()['diary'][0][0]['name']);
    }

    public function test_none_are_told_while_the_unit_is_off(): void
    {
        $this->react($this->posts['diary'][0], $this->viewer, ReactionVocabulary::all()[0]);
        $this->setSnsSetting(Feature::Reactions->settingKey(), false);

        $this->assertSame(['diary' => [[], []], 'topic' => [[], []], 'event' => [[], []]], $this->read());
    }
}
