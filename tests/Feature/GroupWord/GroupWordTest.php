<?php

declare(strict_types=1);

namespace Tests\Feature\GroupWord;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupWord;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class GroupWordTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
        $this->travelTo('2026-01-10 10:00:00');
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->member = $this->join($this->group);
    }

    private function join(Group $group): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->member()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    private function say(string $body, ?Group $group = null): GroupMessage
    {
        return GroupMessage::factory()->create(['group_id' => ($group ?? $this->group)->getKey(), 'member_id' => $this->member->getKey(), 'body' => $body]);
    }

    private function url(string $rest = ''): string
    {
        return "/groups/{$this->group->getKey()}/words{$rest}";
    }

    public function test_the_first_messages_with_a_word_are_found_in_this_group_alone(): void
    {
        $this->say('例の店 elsewhere', Group::factory()->create());
        $first = $this->say('昨日の例の店');
        $this->travel(1)->minutes();
        $this->say('例の店へ');
        $this->say('100%');

        $this->actingAs($this->member)->getJson($this->url('/said?word='.urlencode('例の店')))->assertOk()
            ->assertJsonPath('count', 2)->assertJsonPath('first.0.id', $first->getKey());
        $this->getJson($this->url('/said?word='.urlencode('%_')))->assertJsonPath('count', 0);
    }

    public function test_any_member_adds_changes_and_deletes_a_word(): void
    {
        $message = $this->say('例の店で');
        $this->actingAs($this->member)->post($this->url(), ['word' => ' 例の店 ', 'meaning' => "橋の\nカレー屋", 'message' => $message->getKey()])->assertRedirect();
        $word = GroupWord::sole();
        $this->assertSame(['例の店', '橋の カレー屋', $message->getKey()], [$word->word, $word->meaning, $word->group_message_id]);

        $this->actingAs($this->join($this->group))->post($this->url("/{$word->id}/edit"), ['word' => '例の店', 'meaning' => '閉店しました'])->assertSessionHasNoErrors();
        $this->assertSame('閉店しました', $word->refresh()->meaning);
        $this->post($this->url("/{$word->id}/delete"))->assertRedirect();
        $this->post($this->url("/{$word->id}/delete"))->assertRedirect();
        $this->assertSame(0, GroupWord::count());
    }

    public function test_refuses_a_word_twice_one_too_long_and_a_message_of_another_group(): void
    {
        $this->actingAs($this->member)->post($this->url(), ['word' => '例の店', 'meaning' => 'x']);
        $this->post($this->url(), ['word' => '例の店', 'meaning' => 'y'])->assertSessionHasErrors('word');
        $this->post($this->url(), ['word' => '川', 'meaning' => 'y'])->assertSessionHasErrors('word');
        $this->post($this->url(), ['word' => '川の主', 'meaning' => str_repeat('あ', 201)])->assertSessionHasErrors('meaning');
        $elsewhere = $this->say('川の主', Group::factory()->create());
        $this->post($this->url(), ['word' => '川の主', 'meaning' => 'y', 'message' => $elsewhere->getKey()])->assertSessionHasErrors('message');
    }

    public function test_someone_outside_the_group_neither_reads_nor_writes(): void
    {
        $word = GroupWord::create(['group_id' => $this->group->getKey(), 'word' => '例の店', 'meaning' => 'x']);
        $this->actingAs(Member::factory()->create());
        $this->get($this->url())->assertNotFound();
        $this->getJson($this->url('/said?word=ab'))->assertNotFound();
        $this->post($this->url(), ['word' => 'ab', 'meaning' => 'x'])->assertNotFound();
        $this->post($this->url("/{$word->id}/delete"))->assertNotFound();

        // Open to read, still not to write.
        $this->group->update(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->has('words', 1)->where('canWrite', false));
        $this->post($this->url(), ['word' => 'ab', 'meaning' => 'x'])->assertNotFound();
    }

    public function test_a_word_of_another_group_is_out_of_reach_by_this_ones_address(): void
    {
        $other = GroupWord::create(['group_id' => Group::factory()->create()->getKey(), 'word' => '例の店', 'meaning' => 'x']);
        $this->actingAs($this->member)->post($this->url("/{$other->id}/edit"), ['word' => '例の店', 'meaning' => 'y'])->assertSessionHasErrors('word');
        $this->post($this->url("/{$other->id}/delete"));
        $this->assertSame('x', $other->refresh()->meaning);
    }

    public function test_the_talk_says_which_words_are_older_than_the_reader(): void
    {
        $this->travel(1)->days();
        $message = $this->say('例の店で');
        GroupWord::create(['group_id' => $this->group->getKey(), 'word' => '例の店', 'meaning' => 'x', 'group_message_id' => $message->getKey()]);
        $this->travel(1)->days();
        $newcomer = $this->join($this->group);

        $before = fn (bool $is) => fn (AssertableInertia $page) => $page->where('words.0.before', $is);
        $talk = "/groups/{$this->group->getKey()}/talk";
        $this->actingAs($this->member)->get($talk)->assertInertia($before(false));
        $this->actingAs($newcomer)->get($talk)->assertInertia($before(true));
    }

    public function test_a_word_outlives_the_message_it_came_from(): void
    {
        $message = $this->say('例の店で');
        $word = GroupWord::create(['group_id' => $this->group->getKey(), 'word' => '例の店', 'meaning' => 'x', 'group_message_id' => $message->getKey()]);
        $message->delete();
        $this->assertNull($word->refresh()->group_message_id);
        $this->actingAs($this->member)->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('words.0.first', null));
    }
}
