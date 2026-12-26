<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Polls\PollHost;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListPollsTool;
use App\Mcp\Tools\ReadPollTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ShapesAudience;

class ListPollsToolTest extends McpTestCase
{
    use ShapesAudience;

    private Group $group;

    private Member $reader;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Polls, Feature::GroupEvent, Feature::Timeline, Feature::Friend, Feature::Block] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->group = $this->group(TopicReadAccess::MembersOnly);
        $this->reader = $this->memberOf($this->group);
    }

    private function pollIn(Model $post, mixed ...$draft): Poll
    {
        CreatePoll::in($post, new PollDraft(...['question' => 'Which day?', 'options' => ['Sat', 'Sun'], ...$draft]));

        return Poll::query()->with('options')->where(['pollable_type' => $post->getMorphClass(), 'pollable_id' => $post->getKey()])->sole();
    }

    private function vote(Member $member, Poll $poll): void
    {
        DB::table('poll_votes')->insert([
            'poll_id' => $poll->getKey(), 'poll_option_id' => $poll->options[0]->getKey(), 'member_id' => $member->getKey(), 'created_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $arguments */
    private function list(array $arguments = [], ?Member $as = null): TestResponse
    {
        Sanctum::actingAs($as ?? $this->reader, [McpAbilities::READ, McpAbilities::WRITE, McpAbilities::MEMBER]);

        return OpenPneServer::tool(ListPollsTool::class, $arguments);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<int>
     */
    private function ids(array $arguments = [], ?Member $as = null): array
    {
        $ids = [];
        $this->list($arguments, $as)->assertOk()->assertStructuredContent(function ($json) use (&$ids): void {
            $ids = array_column($json->toArray()['polls'], 'pollId');
            $json->etc();
        });

        return $ids;
    }

    /** @return list<Model> one post of every kind a poll may be in, for each audience it may have */
    private function posts(Member $author, Group ...$groups): array
    {
        $posts = [];
        foreach ($groups as $group) {
            $in = ['group_id' => $group->getKey(), 'member_id' => $author->getKey()];
            $posts[] = $this->say($group, $author, 'talk');
            $posts[] = $topic = GroupTopic::factory()->create($in);
            $posts[] = GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey()]);
            $posts[] = $event = GroupEvent::factory()->create($in);
            $posts[] = GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $author->getKey()]);
        }
        foreach (Visibility::cases() as $visibility) {
            $of = ['member_id' => $author->getKey(), 'visibility' => $visibility];
            $posts[] = $diary = Diary::factory()->create($of);
            $posts[] = DiaryComment::factory()->create(['diary_id' => $diary->getKey()]);
            $posts[] = $post = TimelinePost::factory()->create($of);
            $posts[] = TimelinePost::factory()->create(['in_reply_to_id' => $post->getKey(), 'visibility' => $visibility]);
        }

        return $posts;
    }

    public function test_it_lists_exactly_what_each_member_may_read_of_the_places_they_are_in(): void
    {
        $author = Member::factory()->create();
        $friend = $this->memberOf($this->group);
        $this->befriend($friend, $author);
        $blocked = $this->memberOf($this->group);
        $this->befriend($blocked, $author);
        $this->block($author, $blocked);
        $polls = array_map($this->pollIn(...), $this->posts($author, $this->group));
        $size = count($polls);
        $this->assertGreaterThan(20, $size);

        $counts = [];
        foreach (['author' => $author, 'friend' => $friend, 'blocked' => $blocked, 'member' => $this->reader, 'outsider' => Member::factory()->create()] as $who => $viewer) {
            $listed = $this->ids(as: $viewer);
            if (count($listed) === 20) {
                $listed = [...$listed, ...$this->ids(['before' => $listed[19]], $viewer)];
            }
            $readable = Poll::query()->orderByDesc('id')->get()->filter(fn (Poll $poll): bool => PollHost::canView($poll, $viewer))->modelKeys();

            $this->assertSame(array_values($readable), $listed, $who);
            $counts[$who] = count($listed);
        }

        // 5 in the group, which its author is not in; of 4 audiences with 4 posts each, all, three, none, two and two.
        $this->assertSame(['author' => 16, 'friend' => 17, 'blocked' => 5, 'member' => 13, 'outsider' => 8], $counts);
    }

    public function test_the_polls_of_a_group_one_is_not_in_come_only_when_it_is_named(): void
    {
        $open = $this->group();
        $there = $this->pollIn($this->say($open, $this->memberOf($open), 'elsewhere'));
        $here = $this->pollIn($this->say($this->group, $this->reader, 'here'));
        $this->pollIn(Diary::factory()->create(['visibility' => Visibility::Members]));

        $this->assertNotContains($there->getKey(), $this->ids());
        $this->assertSame([$there->getKey()], $this->ids(['group_id' => $open->getKey()]));
        $this->assertSame([$here->getKey()], $this->ids(['group_id' => $this->group->getKey()]));

        $outsider = Member::factory()->create();
        foreach ([$this->group->getKey(), 99999] as $id) {
            $this->list(['group_id' => $id], $outsider)->assertHasErrors(['No such group']);
        }
    }

    public function test_an_ended_poll_is_left_out_until_it_is_asked_for(): void
    {
        $say = fn (): Model => $this->say($this->group, $this->reader, 'poll');
        $open = $this->pollIn($say());
        $later = $this->pollIn($say(), closesAt: now()->toImmutable()->addHour());
        $past = $this->pollIn($say(), closesAt: now()->toImmutable()->addMinute());
        $ended = $this->pollIn($say(), closesAt: now()->toImmutable()->addHour());
        $ended->update(['closed_at' => now()]);
        $this->travel(1)->minutes();

        // An empty string is what some clients send for an argument they leave out.
        $this->assertSame([$later->getKey(), $open->getKey()], $this->ids(['status' => '']));
        $this->assertSame([$ended->getKey(), $past->getKey()], $this->ids(['status' => 'ended']));
        $this->assertCount(4, $this->ids(['status' => 'all']));
        foreach (Poll::all() as $poll) {
            $this->assertSame($poll->hasEnded(), in_array($poll->getKey(), $this->ids(['status' => 'ended']), true));
        }
    }

    public function test_it_narrows_to_those_unanswered_and_those_one_asked(): void
    {
        $other = $this->joined($this->group, Member::factory()->create(['name' => 'Hanako']));
        $answered = $this->pollIn($this->say($this->group, $other, 'one'));
        $waiting = $this->pollIn($this->say($this->group, $other, 'two'));
        $own = $this->pollIn($this->say($this->group, $this->reader, 'three'));
        $reply = $this->pollIn(TimelinePost::factory()->create([
            'in_reply_to_id' => TimelinePost::factory()->create(['visibility' => Visibility::Members])->getKey(), 'member_id' => $this->reader->getKey(), 'visibility' => Visibility::Members,
        ]));
        $this->vote($this->reader, $answered);
        $this->vote($other, $waiting);

        $this->assertSame([$reply->getKey(), $own->getKey(), $waiting->getKey()], $this->ids(['unanswered' => true]));
        $this->assertSame([$reply->getKey(), $own->getKey()], $this->ids(['asked_by_me' => true]));
    }

    public function test_a_poll_says_who_asked_it_and_where_to_read_on(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'Picnic']);
        $this->pollIn(GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $this->reader->getKey()]));
        $root = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        $this->pollIn(TimelinePost::factory()->create(['in_reply_to_id' => $root->getKey(), 'visibility' => Visibility::Members]));
        $message = $this->say($this->group, $this->reader, 'talk');
        $talk = $this->pollIn($message);
        $this->vote($voter = $this->joined($this->group, Member::factory()->create(['name' => 'Hanako'])), $talk);

        $this->list()->assertDontSee($voter->name)->assertStructuredContent(fn ($json) => $json
            ->where('polls.0.placeType', 'talk-room')->where('polls.0.placeId', $this->group->getKey())
            ->where('polls.0.messageId', $message->getKey())->where('polls.0.voterCount', 1)
            ->where('polls.0.options.0.count', 1)->where('polls.0.options.0.mine', false)
            ->where('polls.1.placeType', 'timeline-post')->where('polls.1.placeId', $root->getKey())->where('polls.1.groupId', null)
            ->where('polls.2.placeType', 'topic')->where('polls.2.placeId', $topic->getKey())->where('polls.2.place', 'Picnic')
            ->where('polls.2.groupId', $this->group->getKey())->where('polls.2.authorId', $this->reader->getKey())->where('polls.2.messageId', null)
            ->etc());

        OpenPneServer::tool(ReadPollTool::class, ['poll_id' => $talk->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('poll.messageId', $message->getKey())->where('poll.options.0.voters.0.name', 'Hanako')->etc());
    }

    public function test_a_unit_switched_off_takes_its_polls_away(): void
    {
        $talk = $this->pollIn($this->say($this->group, $this->reader, 'talk'));
        $diary = $this->pollIn(Diary::factory()->create(['visibility' => Visibility::Members]));

        $this->setSnsSetting(Feature::Diary->settingKey(), false);
        $this->assertSame([$talk->getKey()], $this->ids());

        $this->setSnsSetting(Feature::Diary->settingKey(), true);
        $this->setSnsSetting(Feature::Group->settingKey(), false);
        $this->assertSame([$diary->getKey()], $this->ids());
        $this->list(['group_id' => $this->group->getKey()])->assertHasErrors(['No such group']);
    }

    public function test_with_friends_switched_off_it_still_lists_what_a_friend_may_open(): void
    {
        $author = Member::factory()->create();
        $this->befriend($this->reader, $author);
        $of = ['member_id' => $author->getKey(), 'visibility' => Visibility::Friends];
        $polls = [$this->pollIn(Diary::factory()->create($of)), $this->pollIn(TimelinePost::factory()->create($of))];
        $this->setSnsSetting(Feature::Friend->settingKey(), false);

        $this->assertTrue(PollHost::canView($polls[1], $this->reader));
        $this->assertSame([$polls[1]->getKey(), $polls[0]->getKey()], $this->ids());
    }

    public function test_an_argument_left_blank_is_one_left_out(): void
    {
        $poll = $this->pollIn($this->say($this->group, $this->reader, 'poll'));

        foreach (['', null] as $blank) {
            $this->assertSame([$poll->getKey()], $this->ids(array_fill_keys(['status', 'unanswered', 'asked_by_me', 'group_id', 'before'], $blank)));
        }
    }

    public function test_a_post_deleted_while_the_list_is_read_costs_its_own_poll_alone(): void
    {
        $stays = $this->pollIn($this->say($this->group, $this->reader, 'stays'));
        $goes = $this->say($this->group, $this->reader, 'goes');
        $this->pollIn($goes);
        $gone = false;
        DB::listen(function ($query) use ($goes, &$gone): void {
            if (! $gone && str_contains($query->sql, 'poll_options')) {
                $gone = true;
                DB::table('group_messages')->where('id', $goes->getKey())->delete();
            }
        });

        $this->assertSame([$stays->getKey()], $this->ids());
        $this->assertTrue($gone);
    }

    public function test_a_page_reads_on_and_costs_the_same_however_full_it_is(): void
    {
        $ask = fn (): Poll => $this->pollIn($this->say($this->group, $this->memberOf($this->group), 'poll'));
        $cost = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->ids();

            return count(DB::getQueryLog());
        };
        $first = $ask();
        $this->vote($this->reader, $first);
        $this->vote($this->reader, $ask());
        $cost();
        $few = $cost();
        foreach (range(1, 19) as $ignored) {
            $this->vote($this->reader, $ask());
        }

        $this->assertSame($few, $cost());
        $this->list()->assertStructuredContent(fn ($json) => $json->count('polls', 20)->where('hasOlder', true)->where('olderCursor', $first->getKey() + 1)->etc());
        $this->list(['before' => $first->getKey() + 1])
            ->assertStructuredContent(fn ($json) => $json->count('polls', 1)->where('polls.0.pollId', $first->getKey())->where('hasOlder', false)->where('olderCursor', null)->etc());
    }
}
