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

    public function test_a_renamed_or_deleted_topic_is_told_to_the_open_talk(): void
    {
        $topic = $this->keep($this->said()->getKey(), $last = $this->said()->getKey());
        $touched = fn (): array => $this->getJson("/groups/{$this->room->getKey()}/talk/messages?reactionsAfter=".(int) $this->room->fresh()->talk_reaction_seq - 1)
            ->assertJsonPath('touched.0.id', $last)->json('touched.0.keptTopics');

        $before = (int) $this->room->fresh()->talk_reaction_seq;
        $this->post("/topics/{$topic->getKey()}/edit", ['name' => 'Trip', 'body' => 'more'])->assertRedirect();
        $this->assertSame($before, (int) $this->room->fresh()->talk_reaction_seq);
        $this->post("/topics/{$topic->getKey()}/edit", ['name' => 'Ski trip', 'body' => 'more'])->assertRedirect();
        $this->assertSame('Ski trip', $touched()[0]['name']);
        $this->post("/topics/{$topic->getKey()}/delete")->assertRedirect();
        $this->assertSame([], $touched());
    }

    public function test_the_stretch_is_kept_in_the_order_it_was_said(): void
    {
        [$first, $last] = [$this->said()->getKey(), $this->said()->getKey()];
        $topic = $this->keep($last, $first);

        $this->assertSame([$first, $last], [$topic->talk_from_id, $topic->talk_to_id]);
    }

    public function test_the_chosen_messages_are_read_again_without_the_deleted_and_the_others(): void
    {
        [$first, $gone, $last] = [$this->said(), $this->said(), $this->said()];
        $elsewhere = $this->said($this->group());
        $this->actingAs($this->member)->postJson("/groups/{$this->room->getKey()}/talk/messages/{$gone->getKey()}/delete")->assertSuccessful();
        $ids = implode(',', [$last->getKey(), $gone->getKey(), $first->getKey(), $elsewhere->getKey(), 'x']);

        $this->assertSame([$first->getKey(), $last->getKey()], $this->getJson("/groups/{$this->room->getKey()}/talk/messages?only={$ids}")->assertOk()->json('messages.*.id'));
        $this->actingAs(Member::factory()->create())->getJson("/groups/{$this->room->getKey()}/talk/messages?only={$ids}")->assertNotFound();
    }

    public function test_a_message_of_another_group_is_passed_over(): void
    {
        $elsewhere = $this->said(Group::factory()->create());
        $topic = $this->keep($elsewhere->getKey(), $elsewhere->getKey());

        $this->assertNull($topic->talk_from_id);
        $this->assertNull($topic->talk_to_id);
    }

    /** Its words are no longer brought back, whether it was deleted before the topic was saved or after. */
    public function test_a_message_deleted_while_the_form_was_open_keeps_the_topic_out_of_the_year_in_review(): void
    {
        [$gone, $last] = [$this->said(), $this->said()];
        $this->actingAs($this->member)->postJson("/groups/{$this->room->getKey()}/talk/messages/{$gone->getKey()}/delete")->assertSuccessful();
        $topic = $this->keep($gone->getKey(), $last->getKey());
        $this->assertDatabaseHas('look_back_omissions', ['source_type' => $topic->getMorphClass(), 'source_id' => $topic->getKey()]);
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

    /** The other half of keep.test.tsx: what it writes is read here as the words that were typed. */
    public function test_words_written_as_markdown_show_as_they_were_typed(): void
    {
        $html = BodyRenderer::render('\\# 1'."\n".'\\- 2'."\n".'1\\. 3'."\n".'\\*4\\* &lt;b&gt; &amp;amp; \\`5\\`'."\n".'\\==='."\n".'https://e.com/a_b_c を', BodyFormat::Markdown)->toHtml();

        $this->assertSame("# 1\n- 2\n1. 3\n*4* <b> &amp; `5`\n===\nhttps://e.com/a_b_c を", trim(html_entity_decode(strip_tags($html))));
        $this->assertStringContainsString('href="https://e.com/a_b_c"', $html);
    }
}
