<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListDiariesTool;
use App\Mcp\Tools\ListDiaryCommentsTool;
use App\Mcp\Tools\ListTopicCommentsTool;
use App\Mcp\Tools\ListTopicsTool;
use App\Mcp\Tools\ReadDiaryTool;
use App\Mcp\Tools\ReadPollTool;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Mcp\Tools\ReadTopicTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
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

class PollToolsTest extends TalkToolsTestCase
{
    private Group $group;

    private Member $reader;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Polls, Feature::GroupEvent, Feature::Timeline] as $feature) {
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

    private function chose(Member $member, Poll $poll, int $option): void
    {
        DB::table('poll_votes')->insert([
            'poll_id' => $poll->getKey(),
            'poll_option_id' => $poll->options[$option]->getKey(),
            'member_id' => $member->getKey(),
            'created_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $arguments */
    private function read(string $tool, array $arguments = [], ?Member $as = null): TestResponse
    {
        $this->acting($as ?? $this->reader);

        return OpenPneServer::tool($tool, $arguments);
    }

    public function test_a_talk_message_carries_its_poll_and_the_numbers_so_far(): void
    {
        $poll = $this->pollIn($this->say($this->group, $this->reader, 'Which day?'), closesAt: now()->toImmutable()->addDay());
        $this->say($this->group, $this->reader, 'no poll here');
        $this->chose($this->reader, $poll, 1);
        $this->chose($voter = $this->joined($this->group, 'Hanako'), $poll, 1);

        $this->read(ReadTalkMessagesTool::class, ['group_id' => $this->group->getKey()])
            ->assertOk()->assertDontSee($voter->name)
            ->assertStructuredContent(fn ($json) => $json
                ->where('messages.0.poll', [
                    'pollId' => $poll->getKey(),
                    'question' => 'Which day?',
                    'multiple' => false,
                    'showsNames' => true,
                    'closesAt' => $poll->closes_at->toIso8601String(),
                    'ended' => false,
                    'voterCount' => 2,
                    'options' => [
                        ['optionId' => $poll->options[0]->getKey(), 'label' => 'Sat', 'count' => 0, 'mine' => false],
                        ['optionId' => $poll->options[1]->getKey(), 'label' => 'Sun', 'count' => 2, 'mine' => true],
                    ],
                ])
                ->where('messages.1.poll', null)
                ->etc());
    }

    public function test_a_poll_past_its_deadline_reads_as_ended(): void
    {
        $this->pollIn($this->say($this->group, $this->reader, 'late'), closesAt: now()->toImmutable()->addMinute());
        $this->travel(2)->minutes();

        $this->read(ReadTalkMessagesTool::class, ['group_id' => $this->group->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('messages.0.poll.ended', true)->etc());
    }

    public function test_a_diary_a_topic_and_their_comments_carry_theirs(): void
    {
        $old = ['created_at' => now()->subMinutes(5)];
        $diary = Diary::factory()->create(['visibility' => Visibility::Members, ...$old]);
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey(), ...$old]);
        $ids = array_map(fn (Model $post): int => (int) $this->pollIn($post)->getKey(), [
            'diary' => $diary,
            'diaryComment' => DiaryComment::factory()->create(['diary_id' => $diary->getKey(), ...$old]),
            'topic' => $topic,
            'topicComment' => GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), ...$old]),
        ]);

        $this->read(ReadDiaryTool::class, ['diary_id' => $diary->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('diary.poll.pollId', $ids['diary'])->where('diary.comments.0.poll.pollId', $ids['diaryComment'])->etc());
        $this->read(ReadTopicTool::class, ['topic_id' => $topic->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('topic.poll.pollId', $ids['topic'])->where('topic.comments.0.poll.pollId', $ids['topicComment'])->etc());
        $this->read(ListDiaryCommentsTool::class)->assertStructuredContent(fn ($json) => $json->where('comments.0.poll.pollId', $ids['diaryComment'])->etc());
        $this->read(ListTopicCommentsTool::class)->assertStructuredContent(fn ($json) => $json->where('comments.0.poll.pollId', $ids['topicComment'])->etc());
        $this->read(ListDiariesTool::class)->assertStructuredContent(fn ($json) => $json->where('diaries.0.hasPoll', true)->etc());
        $this->read(ListTopicsTool::class)->assertStructuredContent(fn ($json) => $json->where('topics.0.hasPoll', true)->etc());
    }

    public function test_reading_a_poll_says_who_chose_what_and_where_it_is(): void
    {
        $author = $this->joined($this->group, 'Taro');
        $poll = $this->pollIn(GroupTopic::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $author->getKey(), 'name' => 'Picnic']));
        $this->chose($author, $poll, 0);

        $this->read(ReadPollTool::class, ['poll_id' => $poll->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('poll.options.0.voters', [['memberId' => $author->getKey(), 'name' => 'Taro', 'isAi' => false]])
            ->where('poll.options.1.voters', [])
            ->where('poll.authorName', 'Taro')
            ->where('poll.authorIsAi', false)
            ->where('poll.place', 'Picnic')
            ->etc());
    }

    public function test_a_poll_without_names_names_nobody_to_its_author_either(): void
    {
        $poll = $this->pollIn($this->say($this->group, $this->reader, 'secret ballot'), showsNames: false);
        $this->chose($voter = $this->joined($this->group, 'Hanako'), $poll, 0);

        $this->read(ReadPollTool::class, ['poll_id' => $poll->getKey()])->assertDontSee($voter->name)
            ->assertStructuredContent(fn ($json) => $json
                ->where('poll.showsNames', false)
                ->where('poll.options.0.count', 1)
                ->where('poll.options.0.voters', null)
                ->where('poll.options.1.voters', null)
                ->etc());
    }

    public function test_a_poll_is_read_wherever_its_post_may_be_and_nowhere_else(): void
    {
        $event = $this->pollIn(GroupEvent::factory()->create(['group_id' => $this->group->getKey()]), question: 'Members only?');
        $post = $this->pollIn(TimelinePost::factory()->create(['visibility' => Visibility::Members]));
        $private = $this->pollIn(Diary::factory()->create(['visibility' => Visibility::Private]), question: 'Members only?');

        $this->read(ReadPollTool::class, ['poll_id' => $event->getKey()])->assertHasNoErrors();
        $this->read(ReadPollTool::class, ['poll_id' => $post->getKey()])->assertHasNoErrors();

        $outsider = Member::factory()->create();
        foreach ([$event->getKey(), $private->getKey(), 99999] as $id) {
            $this->read(ReadPollTool::class, ['poll_id' => $id], $outsider)->assertHasErrors(['No such poll'])->assertDontSee('Members only?');
        }

        $this->setSnsSetting(Feature::GroupEvent->settingKey(), false);
        $this->read(ReadPollTool::class, ['poll_id' => $event->getKey()])->assertHasErrors(['No such poll']);
    }

    public function test_switched_off_no_poll_is_told(): void
    {
        $this->pollIn($this->say($this->group, $this->reader, 'Which day?'));
        $this->setSnsSetting(Feature::Polls->settingKey(), false);

        $this->read(ReadTalkMessagesTool::class, ['group_id' => $this->group->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('messages.0.poll', null)->etc());
    }

    public function test_a_thread_longer_than_the_reader_holds_still_asks_for_its_polls_together(): void
    {
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $rows = array_map(fn (int $number): array => [
            'diary_id' => $diary->getKey(), 'member_id' => $this->reader->getKey(), 'number' => $number, 'body' => 'comment', 'created_at' => now(), 'updated_at' => now(),
        ], range(1, 1002));
        array_map(DB::table('diary_comments')->insert(...), array_chunk($rows, 100));
        $first = $this->pollIn(DiaryComment::query()->orderBy('number')->firstOrFail());

        DB::enableQueryLog();
        $this->read(ReadDiaryTool::class, ['diary_id' => $diary->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('diary.comments.0.poll.pollId', $first->getKey())->count('diary.comments', 1002)->etc());
        $this->assertLessThan(60, count(DB::getQueryLog()));
    }

    public function test_a_page_costs_the_same_however_many_polls_it_carries(): void
    {
        $add = function (int $count): void {
            foreach (range(1, $count) as $ignored) {
                $this->chose($this->memberOf($this->group), $this->pollIn($this->say($this->group, $this->memberOf($this->group), 'poll')), 0);
            }
        };
        $cost = function (): int {
            DB::enableQueryLog();
            $this->read(ReadTalkMessagesTool::class, ['group_id' => $this->group->getKey()])->assertOk();
            $count = count(DB::getQueryLog());
            DB::flushQueryLog();
            DB::disableQueryLog();

            return $count;
        };

        $add(2);
        $cost();
        $few = $cost();
        $add(6);

        $this->assertSame($few, $cost());
        $this->assertSame(8, GroupMessage::query()->count());
    }
}
