<?php

declare(strict_types=1);

namespace Tests\Feature\Polls;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Polls\Actions\CastVote;
use App\Features\Polls\Exceptions\PollRefused;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class VoteTest extends PollTestCase
{
    private Group $group;

    private Member $author;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->author = $this->memberOf($this->group);
        $this->member = $this->memberOf($this->group);
    }

    private function message(): GroupMessage
    {
        return GroupMessage::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->author->getKey()]);
    }

    public function test_a_press_votes_moves_and_takes_back(): void
    {
        $poll = $this->pollIn($this->message());

        $this->vote($this->member, $poll, 0)->assertOk()
            ->assertJsonPath('poll.options.0.count', 1)->assertJsonPath('poll.options.0.mine', true)
            ->assertJsonPath('poll.options.0.faces.0.id', $this->member->getKey())->assertJsonPath('message', null);
        $this->vote($this->member, $poll, 0)->assertOk()->assertJsonPath('poll.options.0.count', 1);
        $this->vote($this->member, $poll, 1)->assertOk()
            ->assertJsonPath('poll.options.0.count', 0)->assertJsonPath('poll.options.1.count', 1)->assertJsonPath('poll.voters', 1);
        // A press on what was already left behind.
        $this->vote($this->member, $poll, 0, false)->assertOk()->assertJsonPath('poll.options.1.count', 1);
        $this->vote($this->member, $poll, 1, false)->assertOk()->assertJsonPath('poll.voters', 0);
    }

    public function test_several_choices_count_one_voter(): void
    {
        $poll = $this->pollIn($this->message(), multiple: true);

        $this->vote($this->member, $poll, 0)->assertOk();
        $this->vote($this->author, $poll, 2)->assertOk();
        $this->vote($this->member, $poll, 2)->assertOk()
            ->assertJsonPath('poll.voters', 2)
            ->assertJsonPath('poll.options.0.count', 1)
            ->assertJsonPath('poll.options.2.count', 2);
    }

    public function test_a_choice_of_another_poll_and_a_malformed_vote_write_nothing(): void
    {
        $poll = $this->pollIn($this->message());
        $other = $this->pollIn($this->message());

        $this->actingAs($this->member)->postJson("/polls/{$poll->getKey()}/vote", ['option' => $other->options[0]->getKey(), 'chosen' => true])->assertNotFound();
        $this->postJson("/polls/{$poll->getKey()}/vote", ['option' => ['x'], 'chosen' => true])->assertUnprocessable();
        $this->postJson("/polls/{$poll->getKey()}/vote", ['option' => $poll->options[0]->getKey()])->assertUnprocessable();
        $this->postJson('/polls/999999/vote', ['option' => 1, 'chosen' => true])->assertNotFound();

        $this->assertDatabaseCount('poll_votes', 0);
    }

    public function test_the_deadline_is_judged_when_the_vote_arrives(): void
    {
        $poll = $this->pollIn($this->message(), closesAt: now()->addHour()->toImmutable());
        $this->vote($this->member, $poll, 0)->assertOk()->assertJsonPath('poll.ended', false);

        $this->travel(61)->minutes();

        $this->vote($this->member, $poll, 1)->assertConflict()
            ->assertJsonPath('poll.ended', true)->assertJsonPath('poll.options.0.count', 1)
            ->assertJsonPath('message', __('This poll has ended.'));
        $this->vote($this->member, $poll, 0, false)->assertConflict();
        $this->assertDatabaseCount('poll_votes', 1);
    }

    public function test_its_author_ends_reopens_and_deletes_it(): void
    {
        $message = $this->message();
        $poll = $this->pollIn($message, closesAt: now()->addHour()->toImmutable());
        $url = "/polls/{$poll->getKey()}";
        foreach (['close', 'reopen', 'delete'] as $act) {
            $this->actingAs($this->member)->postJson("{$url}/{$act}")->assertNotFound();
        }

        $this->actingAs($this->author)->postJson("{$url}/close")->assertOk()->assertJsonPath('poll.ended', true);
        $this->vote($this->member, $poll, 0)->assertConflict();
        $this->actingAs($this->author)->postJson("{$url}/reopen")->assertOk()->assertJsonPath('poll.ended', false);
        $this->assertNotNull($poll->refresh()->closes_at, 'a deadline still ahead was dropped');

        $this->travel(2)->hours();
        $this->postJson("{$url}/reopen")->assertOk()->assertJsonPath('poll.ended', false)->assertJsonPath('poll.closesAt', null);
        $this->vote($this->member, $poll, 0)->assertOk();

        $this->actingAs($this->author)->postJson("{$url}/delete")->assertOk()->assertJsonPath('poll', null);
        foreach (['polls', 'poll_options', 'poll_votes'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertModelExists($message);
        $this->postJson("{$url}/delete")->assertNotFound();
    }

    public function test_an_author_who_has_left_the_group_manages_nothing(): void
    {
        $poll = $this->pollIn($this->message());
        DB::table('group_members')->where('member_id', $this->author->getKey())->delete();

        $this->actingAs($this->author)->postJson("/polls/{$poll->getKey()}/close")->assertNotFound();
        $this->vote($this->author, $poll, 0)->assertNotFound();
    }

    /** @return array<string, array{string, bool, bool}> post, whether an outsider reads it, whether they vote */
    public static function posts(): array
    {
        return [
            'talk' => ['talk', true, false],
            'topic' => ['topic', true, false],
            'topic comment' => ['topicComment', true, false],
            'event' => ['event', true, false],
            'event comment' => ['eventComment', true, false],
            'timeline' => ['timeline', true, true],
            'reply' => ['reply', true, true],
            'diary' => ['diary', true, true],
            'diary comment' => ['diaryComment', true, true],
            'friends-only diary' => ['friendsDiary', false, false],
            'comment on a friends-only diary' => ['friendsDiaryComment', false, false],
        ];
    }

    private function post_(string $kind): Model
    {
        $by = ['member_id' => $this->author->getKey()];
        $in = [...$by, 'group_id' => $this->group->getKey()];
        $diary = fn (Visibility $visibility): Diary => Diary::factory()->create([...$by, 'visibility' => $visibility]);
        $post = fn (): TimelinePost => TimelinePost::factory()->create([...$by, 'visibility' => Visibility::Members]);

        return match ($kind) {
            'talk' => $this->message(),
            'topic' => GroupTopic::factory()->create($in),
            'topicComment' => GroupTopicComment::factory()->create([...$by, 'group_topic_id' => GroupTopic::factory()->create($in)]),
            'event' => GroupEvent::factory()->create($in),
            'eventComment' => GroupEventComment::factory()->create([...$by, 'group_event_id' => GroupEvent::factory()->create($in)]),
            'timeline' => $post(),
            'reply' => TimelinePost::factory()->replyTo($post())->create([...$by, 'visibility' => Visibility::Members]),
            'diary' => $diary(Visibility::Members),
            'diaryComment' => DiaryComment::factory()->create([...$by, 'diary_id' => $diary(Visibility::Members)]),
            'friendsDiary' => $diary(Visibility::Friends),
            'friendsDiaryComment' => DiaryComment::factory()->create([...$by, 'diary_id' => $diary(Visibility::Friends)]),
        };
    }

    #[DataProvider('posts')]
    public function test_who_sees_and_who_votes_is_the_posts_own_rule(string $kind, bool $reads, bool $votes): void
    {
        $poll = $this->pollIn($this->post_($kind));
        $outsider = Member::factory()->create();

        $this->vote($this->author, $poll, 0)->assertOk()->assertJsonPath('poll.voters', 1);
        $this->vote($outsider, $poll, 1)->assertStatus($votes ? 200 : 404);
        $shown = $this->actingAs($outsider)->get("/polls/{$poll->getKey()}");
        $reads ? $shown->assertRedirect() : $shown->assertNotFound();
        $this->getJson("/polls/{$poll->getKey()}/voters")->assertStatus($reads ? 200 : 404);
        if ($reads) {
            $this->get(strtok((string) $shown->headers->get('Location'), '#'))->assertOk();
        }

        $blocked = $this->memberOf($this->group);
        DB::table('member_blocks')->insert(['blocker_id' => $this->author->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);
        if (! in_array($kind, ['talk', 'topic', 'topicComment', 'event', 'eventComment'], true)) {
            $this->vote($blocked, $poll, 1)->assertNotFound();
        }

        $poll->pollable()->first()->delete();
        $this->vote($this->author, $poll, 1)->assertNotFound();
        $this->get("/polls/{$poll->getKey()}")->assertNotFound();
    }

    /** Both come from one address, so a browser going back must not take the one for the other. */
    public function test_the_names_say_that_their_answer_follows_accept(): void
    {
        $poll = $this->pollIn($this->post_('talk'));
        config(['openpne.surface_mode' => 'classic_default']);

        $this->actingAs($this->member);
        foreach ([$this->get("/polls/{$poll->getKey()}/voters"), $this->getJson("/polls/{$poll->getKey()}/voters")] as $answer) {
            $this->assertContains('Accept', $answer->assertOk()->baseResponse->getVary());
        }
    }

    public function test_a_members_only_board_keeps_its_polls_in(): void
    {
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $poll = $this->pollIn($this->post_('topicComment'));

        $this->actingAs(Member::factory()->create())->get("/polls/{$poll->getKey()}")->assertNotFound();
        $this->getJson("/polls/{$poll->getKey()}/voters")->assertNotFound();
        $this->actingAs($this->member)->get("/polls/{$poll->getKey()}")->assertRedirect();
    }

    public function test_hidden_names_reach_nobody(): void
    {
        $poll = $this->pollIn($this->message(), showsNames: false);
        $this->vote($this->member, $poll, 0)->assertOk()->assertJsonPath('poll.options.0.faces', [])->assertJsonPath('poll.options.0.mine', true);

        $answer = $this->vote($this->author, $poll, 1)->assertOk()->assertJsonPath('poll.voters', 2);
        $this->assertStringNotContainsString($this->member->name, $answer->getContent());
        $this->getJson("/polls/{$poll->getKey()}/voters")->assertNotFound();
    }

    public function test_the_voters_are_listed_by_choice(): void
    {
        $poll = $this->pollIn($this->message());
        $this->vote($this->member, $poll, 1);
        $this->vote($this->author, $poll, 1);

        $this->getJson("/polls/{$poll->getKey()}/voters")->assertOk()
            ->assertJsonPath('options.0.members', [])
            ->assertJsonPath('options.1.members.*.id', [$this->member->getKey(), $this->author->getKey()]);
    }

    public function test_the_unit_and_the_posts_own_unit_both_switch_it_off(): void
    {
        $poll = $this->pollIn($this->message());

        foreach ([SnsSettingKey::FeaturePollsEnabled, SnsSettingKey::FeatureGroupTalkEnabled] as $switch) {
            $this->setSnsSetting($switch, false);
            $this->vote($this->member, $poll, 0)->assertNotFound();
            $this->get("/polls/{$poll->getKey()}")->assertNotFound();
            $this->setSnsSetting($switch, true);
        }

        $this->vote($this->member, $poll, 0)->assertOk();
    }

    public function test_a_vote_reaches_an_open_talk_page_and_a_repeated_one_does_not(): void
    {
        $poll = $this->pollIn($this->message());
        $seq = fn (): int => (int) DB::table('groups')->where('id', $this->group->getKey())->value('talk_reaction_seq');
        $changes = fn (int $after) => $this->actingAs($this->author)->getJson("/groups/{$this->group->getKey()}/talk/messages?reactionsAfter={$after}")->assertOk();
        $before = $seq();

        $this->vote($this->member, $poll, 0)->assertOk();
        $changes($before)->assertJsonPath('touched.0.poll.options.0.count', 1);
        $after = $seq();

        $this->vote($this->member, $poll, 0)->assertOk();
        $this->assertSame($after, $seq());

        $this->actingAs($this->author)->postJson("/polls/{$poll->getKey()}/close")->assertOk();
        $changes($after)->assertJsonPath('touched.0.poll.ended', true);
    }

    public function test_a_post_or_poll_gone_since_the_gate_is_refused(): void
    {
        $poll = $this->pollIn($this->message());
        $option = (int) $poll->options[0]->getKey();
        DB::table('polls')->where('id', $poll->getKey())->delete();

        $this->expectException(PollRefused::class);
        app(CastVote::class)($this->member, Poll::make()->forceFill($poll->getAttributes())->setRelation('pollable', $poll->pollable), $option, true);
    }

    public function test_a_classic_press_returns_to_the_poll(): void
    {
        $diary = $this->post_('diary');
        $poll = $this->pollIn($diary);
        $page = "http://localhost/diary/{$diary->getKey()}";

        $this->actingAs($this->member)->post("/polls/{$poll->getKey()}/vote", ['option' => $poll->options[0]->getKey(), 'chosen' => '1'], ['Referer' => $page])
            ->assertRedirect("{$page}#poll-{$poll->getKey()}");
        $poll->update(['closed_at' => now()]);
        $this->post("/polls/{$poll->getKey()}/vote", ['option' => $poll->options[0]->getKey(), 'chosen' => '0'], ['Referer' => 'https://elsewhere.example/x'])
            ->assertRedirect("{$page}#poll-{$poll->getKey()}")->assertSessionHas('error');
    }

    public function test_classic_draws_the_poll_with_a_form_for_each_choice_and_a_page_of_names(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $diary = $this->post_('diary');
        $poll = $this->pollIn($diary, options: ['<b>Sat</b>', 'Sun']);
        $this->vote($this->author, $poll, 0);

        $page = $this->actingAs($this->member)->get("/diary/{$diary->getKey()}")->assertOk()
            ->assertSee('id="poll-'.$poll->getKey().'"', false)->assertSee('<b>Sat</b>')->assertDontSee('<b>Sat</b>', false);
        $this->assertSame(2, substr_count($page->getContent(), route('polls.vote', $poll).'"'));

        $this->get("/polls/{$poll->getKey()}/voters")->assertOk()->assertSee($this->author->name)->assertSee('Which day?')->assertDontSee($this->member->name.'</a></td>', false);
        $poll->update(['closed_at' => now()]);
        $this->get("/diary/{$diary->getKey()}")->assertDontSee(route('polls.vote', $poll).'"', false)->assertSee(__('Ended'));
    }
}
