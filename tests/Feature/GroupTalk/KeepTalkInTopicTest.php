<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;

/** docs/internals/group-talk.md, "Keeping what was said". */
class KeepTalkInTopicTest extends TalkTestCase
{
    private Member $member;

    private Group $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->room = $this->group(TopicReadAccess::MembersOnly);
        $this->member = $this->memberOf($this->room);
    }

    private function said(?Group $group = null): GroupMessage
    {
        return GroupMessage::factory()->create(['group_id' => ($group ?? $this->room)->getKey(), 'member_id' => $this->member->getKey()]);
    }

    private function keep(int $from, int $to): GroupTopic
    {
        $this->actingAs($this->member)->post("/groups/{$this->room->getKey()}/topics", ['name' => 'Trip', 'body' => 'words', 'talk_from' => $from, 'talk_to' => $to])->assertRedirect();

        return GroupTopic::latest('id')->firstOrFail();
    }

    public function test_the_topic_leads_to_the_talk_and_the_talk_to_the_topic_on_open_screens(): void
    {
        [$first, $last] = [$this->said(), $this->said()];
        $topic = $this->keep($first->getKey(), $last->getKey());

        $this->get("/topics/{$topic->getKey()}")->assertInertia(fn ($page) => $page->where('topic.talk.messageId', $first->getKey()));
        $touched = $this->getJson("/groups/{$this->room->getKey()}/talk/messages?reactionsAfter=0")->assertJsonCount(1, 'touched')->json('touched.0');
        $this->assertSame([$last->getKey(), [['id' => $topic->getKey(), 'name' => 'Trip']]], [$touched['id'], $touched['keptTopics']]);
    }

    public function test_a_message_of_another_group_is_passed_over(): void
    {
        $elsewhere = $this->said(Group::factory()->create());
        $topic = $this->keep($elsewhere->getKey(), $elsewhere->getKey());

        $this->assertNull($topic->talk_from_id);
        $this->assertNull($topic->talk_to_id);
    }

    public function test_the_topic_outlives_the_messages_and_the_messages_the_topic(): void
    {
        [$first, $last] = [$this->said(), $this->said()];
        $topic = $this->keep($first->getKey(), $last->getKey());

        $this->postJson("/groups/{$this->room->getKey()}/talk/messages/{$first->getKey()}/delete")->assertSuccessful();
        $this->get("/topics/{$topic->getKey()}")->assertOk()->assertInertia(fn ($page) => $page->where('topic.talk', null));
        $this->post("/topics/{$topic->getKey()}/delete")->assertRedirect();
        $this->getJson("/groups/{$this->room->getKey()}/talk/messages")->assertJsonPath('messages.0.keptTopics', []);
    }

    public function test_who_may_not_post_a_topic_keeps_nothing(): void
    {
        $message = $this->said();
        $this->actingAs(Member::factory()->create())->post("/groups/{$this->room->getKey()}/topics", ['name' => 'x', 'body' => 'y', 'talk_from' => $message->getKey(), 'talk_to' => $message->getKey()])->assertNotFound();
        $this->assertSame(0, GroupTopic::count());
    }

    /** The other half of keep.test.ts: what it writes is read here as the words that were typed. */
    public function test_words_written_as_markdown_show_as_they_were_typed(): void
    {
        $html = BodyRenderer::render('\\# 1'."\n".'\\- 2'."\n".'1\\. 3'."\n".'\\*4\\* &lt;b&gt; &amp;amp; \\`5\\`'."\n".'\\==='."\n".'https://e.com/a_b_c を', BodyFormat::Markdown)->toHtml();

        $this->assertSame("# 1\n- 2\n1. 3\n*4* <b> &amp; `5`\n===\nhttps://e.com/a_b_c を", trim(html_entity_decode(strip_tags($html))));
        $this->assertStringContainsString('href="https://e.com/a_b_c"', $html);
    }
}
