<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Features\AiAccount\Calls\CallAct;
use App\Features\AiAccount\Calls\CallEvent;
use App\Features\AiAccount\Calls\CallPlace;
use App\Features\AiAccount\Calls\RecordCall;
use App\Features\AiAccount\Serializers\AiCallSerializer;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\AiCall;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Calls without a name: whatever its owner writes where they asked for it, and answers to its polls (docs/internals/ai-calls.md). */
class AiCallByOwnerTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Member $ai;

    private Member $other;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Reactions, Feature::Polls, Feature::GroupEvent] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->owner = Member::factory()->create();
        $this->ai = Member::factory()->aiAccount($this->owner)->create(['name' => 'Sora']);
        $this->other = Member::factory()->create();
        $this->group = Group::factory()->create();
        foreach ([$this->owner, $this->ai, $this->other] as $member) {
            GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);
        }
    }

    private function hear(bool $on = true, ?Member $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'member')
            ->post("/member/config/ai/{$this->ai->getKey()}/calls/groups/{$this->group->getKey()}", ['on' => $on]);
    }

    private function say(Member $by, string $body = 'Hello', mixed ...$more): GroupMessage
    {
        return app(CreateGroupMessage::class)($by, $this->group, $body, ...$more);
    }

    private function named(Member $whom): array
    {
        return [['member_id' => (int) $whom->getKey(), 'offset' => 0, 'length' => mb_strlen('@'.$whom->name)]];
    }

    /** @return list<array{string, string, int, int|null}> */
    private function calls(): array
    {
        return AiCall::orderBy('id')->get()->map(fn (AiCall $call): array => [$call->act->value, $call->place->value, $call->place_id, $call->comment_id])->all();
    }

    private function poll(bool $names = true, ?Member $by = null): Poll
    {
        CreatePoll::in($this->say($by ?? $this->ai, 'Go on?'), new PollDraft('Go on?', ['Yes', 'No'], showsNames: $names));

        return Poll::query()->with('options')->latest('id')->firstOrFail();
    }

    private function vote(Member $by, Poll $poll, int $option, bool $chosen = true): TestResponse
    {
        $this->app->forgetScopedInstances();

        return $this->actingAs($by, 'member')->postJson("/polls/{$poll->getKey()}/vote", ['option' => $poll->options[$option]->getKey(), 'chosen' => $chosen]);
    }

    public function test_the_owner_alone_turns_it_on_for_one_group(): void
    {
        $this->say($this->owner);
        $this->assertSame([], $this->calls());

        $this->hear(as: $this->other)->assertNotFound();
        $this->hear()->assertRedirect("/member/config/ai/{$this->ai->getKey()}");
        $this->assertSame([['id' => $this->group->getKey(), 'name' => $this->group->name, 'on' => true]], AiCallSerializer::panel($this->ai)['hearing']);

        $message = $this->say($this->owner);
        $this->say($this->other);
        $this->assertSame([['wrote', 'talk-message', $message->getKey(), null]], $this->calls());

        $this->hear(false);
        $this->say($this->owner);
        $this->assertCount(1, $this->calls());

        GroupMember::where('member_id', $this->ai->getKey())->delete();
        $this->hear()->assertNotFound();
        $this->assertSame([], AiCallSerializer::panel($this->ai)['hearing']);
    }

    public function test_a_message_to_somebody_else_is_not_for_it_and_one_to_it_calls_once(): void
    {
        $this->hear();
        $its = $this->say($this->ai);
        $others = $this->say($this->other);
        $own = $this->say($this->owner);
        AiCall::query()->delete();

        $this->say($this->owner, inReplyTo: $others);
        $this->say($this->owner, '@'.$this->other->name.' hi', $this->named($this->other));
        GroupMessage::whereKey($others->getKey())->update(['member_id' => null]);
        $this->say($this->owner, inReplyTo: $others->refresh());
        $this->assertSame([], $this->calls());

        $answer = $this->say($this->owner, inReplyTo: $its);
        $more = $this->say($this->owner, inReplyTo: $own);
        $named = $this->say($this->owner, '@Sora hi', $this->named($this->ai));
        $this->assertSame([$answer->getKey(), $more->getKey(), $named->getKey()], array_column($this->calls(), 2));
    }

    public function test_what_the_owner_writes_on_the_board_calls_it_once_too(): void
    {
        $this->hear();
        $this->actingAs($this->owner, 'member')->post("/groups/{$this->group->getKey()}/topics", ['name' => 'Task', 'body' => 'Do this'])->assertRedirect();
        $topic = GroupTopic::sole();
        $comment = app(CreateTopicComment::class)($this->owner, $topic, 'And this');
        app(CreateTopicComment::class)($this->other, $topic, 'Not for it');
        $event = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->other->getKey(), 'open_date' => today()->addWeek()]);
        $onEvent = app(CreateEventComment::class)($this->owner, $event, 'Shall we?');
        $its = GroupTopic::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->ai->getKey()]);
        $answer = app(CreateTopicComment::class)($this->owner, $its, 'Yes');

        $this->assertSame([
            ['wrote', 'topic', $topic->getKey(), null],
            ['wrote', 'topic', $topic->getKey(), $comment->getKey()],
            ['wrote', 'event', $event->getKey(), $onEvent->getKey()],
            ['wrote', 'topic', $its->getKey(), $answer->getKey()],
        ], $this->calls());
    }

    public function test_the_owners_reaction_to_what_it_wrote_calls_it(): void
    {
        $its = $this->say($this->ai);
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->other->getKey()]);
        $comment = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $this->ai->getKey()]);
        $react = function (Member $by, string $url): void {
            $this->app->forgetScopedInstances();
            $this->actingAs($by, 'member')->postJson($url, ['emoji' => ReactionVocabulary::LIKE])->assertSuccessful();
        };
        $message = "/groups/{$this->group->getKey()}/talk/messages/{$its->getKey()}/reactions";
        $react($this->owner, $message);
        $this->assertSame([], $this->calls());

        $this->hear();
        $react($this->other, $message);
        $react($this->owner, "/groups/{$this->group->getKey()}/talk/messages/{$this->say($this->other)->getKey()}/reactions");
        $this->assertSame([], $this->calls());
        $react($this->owner, "/topics/comments/{$comment->getKey()}/reactions");
        $this->assertSame([['reacted', 'topic', $topic->getKey(), $comment->getKey()]], $this->calls());
        $this->assertStringContainsString("read-topic, topic_id {$topic->getKey()}: comment {$comment->getKey()}", CallEvent::howToAnswer(AiCall::sole()));
    }

    public function test_an_owner_is_not_held_back_as_another_caller_is(): void
    {
        for ($i = 0; $i < RecordCall::PER_HOUR; $i++) {
            $last = app(RecordCall::class)($this->ai, $this->owner, CallPlace::TalkMessage, $i + 1, (int) $this->group->getKey());
        }
        $this->assertNull($last->held);
        $this->assertNotNull(app(RecordCall::class)($this->ai, $this->owner, CallPlace::TalkMessage, 99, (int) $this->group->getKey())->held);
    }

    public function test_nothing_is_heard_while_mcp_is_off_or_by_an_account_that_may_not_log_in(): void
    {
        $this->hear();
        $this->ai->forceFill(['is_login_rejected' => true])->save();
        $this->say($this->owner);
        $this->ai->forceFill(['is_login_rejected' => false])->save();
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, false);
        $this->say($this->owner);
        $this->assertSame([], $this->calls());
    }

    public function test_every_change_of_an_answer_to_its_poll_calls_it(): void
    {
        $poll = $this->poll();
        $this->vote($this->other, $poll, 0)->assertOk();
        $this->vote($this->other, $poll, 0)->assertOk();
        $this->assertCount(1, $this->calls());
        $this->vote($this->other, $poll, 1)->assertOk();
        $this->vote($this->other, $poll, 1, false)->assertOk();

        $calls = AiCall::all();
        $this->assertCount(3, $calls);
        $this->assertSame([CallAct::Voted, CallPlace::TalkMessage, (int) $poll->pollable_id, (int) $poll->getKey(), $this->other->getKey()],
            [$calls[0]->act, $calls[0]->place, $calls[0]->place_id, $calls[0]->poll_id, $calls[0]->caller_id]);
        $this->assertStringContainsString("read-poll, poll_id {$poll->getKey()}", CallEvent::howToAnswer($calls[0]));
        $this->assertSame($poll->getKey(), CallEvent::occurrence($calls[0])['data']['pollId']);
    }

    public function test_a_poll_without_names_does_not_say_who_answered(): void
    {
        $this->vote($this->other, $this->poll(names: false), 0)->assertOk();

        $this->assertNull(AiCall::sole()->caller_id);
        $this->assertNull(AiCallSerializer::panel($this->ai)['recent'][0]['caller']);
        $this->assertStringNotContainsString((string) $this->other->name, (string) json_encode(CallEvent::occurrence(AiCall::sole())));
    }

    #[TestWith(['a person made it'])]
    #[TestWith(['a block'])]
    #[TestWith(['it has left'])]
    public function test_an_answer_that_is_not_for_it_calls_nobody(string $why): void
    {
        $poll = $this->poll(by: $why === 'a person made it' ? $this->owner : null);
        if ($why === 'a block') {
            DB::table('member_blocks')->insert(['blocker_id' => $this->other->getKey(), 'blocked_id' => $this->owner->getKey(), 'created_at' => now()]);
        }
        if ($why === 'it has left') {
            GroupMember::where('member_id', $this->ai->getKey())->delete();
        }

        $this->vote($this->other, $poll, 0)->assertOk();
        $this->assertSame([], $this->calls());
    }

    public function test_an_owner_who_is_not_in_the_group_ends_its_poll_there_too(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey()]);
        CreatePoll::in(app(CreateTopicComment::class)($this->ai, $topic, 'Go on?'), new PollDraft('Go on?', ['Yes', 'No']));
        GroupMember::where('member_id', $this->owner->getKey())->delete();
        $url = '/polls/'.Poll::sole()->getKey().'/close';

        $this->actingAs($this->owner, 'member')->postJson($url)->assertOk()->assertJsonPath('poll.canVote', false)->assertJsonPath('poll.ended', true);
        $this->group->forceFill(['topic_read_access' => TopicReadAccess::MembersOnly])->save();
        $this->app->forgetScopedInstances();
        $this->actingAs($this->owner, 'member')->postJson($url)->assertNotFound();
    }

    public function test_the_owner_ends_reopens_and_deletes_its_poll_and_nobody_else_does(): void
    {
        $poll = $this->poll();
        $press = function (Member $by, string $what) use ($poll): TestResponse {
            $this->app->forgetScopedInstances();

            return $this->actingAs($by, 'member')->postJson("/polls/{$poll->getKey()}/{$what}");
        };

        $press($this->other, 'close')->assertNotFound();
        $press($this->owner, 'close')->assertOk()->assertJsonPath('poll.ended', true)->assertJsonPath('poll.canManage', true);
        $press($this->owner, 'reopen')->assertOk()->assertJsonPath('poll.ended', false);
        $press($this->owner, 'delete')->assertOk();
        $this->assertSame(0, Poll::count());
        $this->assertSame(1, GroupMessage::count());
    }
}
