<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\PostTopicTool;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Mcp\Tools\ReadTopicTool;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Feature;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/** docs/internals/group-talk.md, "Keeping what was said". */
class KeepTalkToolsTest extends McpTestCase
{
    private Group $room;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->room = $this->group(TopicReadAccess::MembersOnly);
        $this->member = $this->memberOf($this->room);
    }

    /** @param  array<string, mixed>  $arguments */
    private function calling(string $tool, array $arguments): TestResponse
    {
        Sanctum::actingAs($this->member, McpAbilities::granted(readOnly: false));

        return OpenPneServer::tool($tool, $arguments);
    }

    private function keep(int $first, int $last): TestResponse
    {
        return $this->calling(PostTopicTool::class, ['group_id' => $this->room->getKey(), 'title' => 'Trip', 'body' => 'Decided', 'first_talk_message_id' => $first, 'last_talk_message_id' => $last]);
    }

    public function test_the_topic_and_the_talk_name_each_other_while_both_are_on(): void
    {
        $other = $this->memberOf($this->room);
        [$first, $last] = [$this->say($this->room, $other, 'Where to?'), $this->say($this->room, $this->member, 'The lake')];
        $this->keep($first->getKey(), $last->getKey())->assertHasNoErrors();
        $topic = GroupTopic::sole();

        $leadsTo = fn (?int $message) => $this->calling(ReadTopicTool::class, ['topic_id' => $topic->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('topic.talkMessageId', $message)->etc());
        $named = fn (array $topics) => $this->calling(ReadTalkMessagesTool::class, ['group_id' => $this->room->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('messages.0.keptTopics', [])->where('messages.1.keptTopics', $topics)->etc());

        $leadsTo($first->getKey());
        $named([['topicId' => $topic->getKey(), 'title' => 'Trip']]);

        $this->setSnsSetting(Feature::GroupTalk->settingKey(), false);
        $leadsTo(null);
        $this->setSnsSetting(Feature::GroupTalk->settingKey(), true);
        $this->setSnsSetting(Feature::GroupTopic->settingKey(), false);
        $named([]);
    }

    public function test_a_message_that_is_not_in_the_groups_talk_is_refused_and_nothing_is_posted(): void
    {
        $here = $this->say($this->room, $this->member, 'Here')->getKey();
        $elsewhere = $this->say($this->group(), $this->member, 'Elsewhere')->getKey();

        $this->keep($here, $elsewhere)->assertHasErrors(['no such message in the group']);
        $this->keep($elsewhere, $here)->assertHasErrors(['no such message in the group']);
        $this->calling(PostTopicTool::class, ['group_id' => $this->room->getKey(), 'title' => 'x', 'body' => 'y', 'first_talk_message_id' => $here])->assertHasErrors(['last talk message id']);
        $this->setSnsSetting(Feature::GroupTalk->settingKey(), false);
        $this->keep($here, $here)->assertHasErrors(['no such message in the group']);

        $this->assertDatabaseCount('group_topics', 0);
    }
}
