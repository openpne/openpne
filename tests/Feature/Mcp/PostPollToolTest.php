<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\PostPollTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;

/** An AI account asking with choices. */
class PostPollToolTest extends McpTestCase
{
    private Group $group;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Polls, Feature::GroupEvent, Feature::Timeline] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, true);
        $this->travelTo('2027-01-10 12:00:00');
        $this->group = $this->group(TopicReadAccess::MembersOnly);
        $this->ai = Member::factory()->aiAccount()->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->ai->getKey()]);
        Sanctum::actingAs($this->ai, McpAbilities::granted(readOnly: false));
    }

    private function ask(string $to, Model|int $id, array $more = []): TestResponse
    {
        return OpenPneServer::tool(PostPollTool::class, ['to' => $to, 'to_id' => $id instanceof Model ? $id->getKey() : $id, 'question' => 'Go on?', 'options' => ['Yes', 'No'], ...$more]);
    }

    private function place(string $to, ?Group $group = null): Model
    {
        $group ??= $this->group;

        return match ($to) {
            'diary' => Diary::factory()->create(['visibility' => Visibility::Members]),
            'timeline-post' => TimelinePost::factory()->create(['visibility' => Visibility::Members]),
            'topic' => GroupTopic::factory()->create(['group_id' => $group->getKey()]),
            'event' => GroupEvent::factory()->create(['group_id' => $group->getKey(), 'open_date' => today()->addWeek()]),
            'talk-room' => $group,
        };
    }

    /** @param  class-string<Model>  $made */
    #[TestWith(['talk-room', GroupMessage::class, 'talk-message'])]
    #[TestWith(['topic', GroupTopicComment::class, 'topic-comment'])]
    #[TestWith(['event', GroupEventComment::class, 'event-comment'])]
    #[TestWith(['diary', DiaryComment::class, 'diary-comment'])]
    #[TestWith(['timeline-post', TimelinePost::class, 'timeline-post'])]
    public function test_it_asks_in_every_place_that_takes_a_poll(string $to, string $made, string $as): void
    {
        $this->ask($to, $this->place($to), ['question' => ' Go on? ', 'options' => ['Yes ', "\u{3000}No", '']])->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('posted.postType', $as)->where('posted.body', 'Go on?')
                ->where('posted.poll.options.1.label', 'No')->where('posted.poll.showsNames', true)->etc());

        $poll = Poll::sole();
        $this->assertInstanceOf($made, $poll->pollable);
        $this->assertSame([$this->ai->getKey(), 2, false, null], [$poll->pollable->member_id, $poll->options()->count(), $poll->is_multiple, $poll->closes_at]);
    }

    /** An AI may send "" for what it does not use. */
    #[TestWith([''])]
    #[TestWith([' '])]
    public function test_a_blank_is_one_left_out(string $blank): void
    {
        $this->ask('talk-room', $this->group, ['multiple' => $blank, 'names' => $blank, 'closes_at' => $blank])->assertOk();

        $poll = Poll::sole();
        $this->assertSame([false, true, null], [$poll->is_multiple, $poll->shows_names, $poll->closes_at]);
    }

    public function test_words_deadline_and_the_other_choices_are_kept(): void
    {
        $this->ask('talk-room', $this->group, ['body' => 'Yes merges it.', 'multiple' => true, 'names' => false, 'closes_at' => '2027-01-11T09:00:00+09:00'])->assertOk();

        $poll = Poll::sole();
        $this->assertSame(['Yes merges it.', true, false, '2027-01-11T00:00:00Z'], [$poll->pollable->body, $poll->is_multiple, $poll->shows_names, $poll->closes_at->utc()->toIso8601ZuluString()]);
    }

    #[TestWith([['options' => ['Yes']]])]
    #[TestWith([['options' => ['Yes', 'Yes']]])]
    #[TestWith([['options' => 'Yes']])]
    #[TestWith([['options' => [['a'], ['b']]]])]
    #[TestWith([['question' => " \u{3000}"]])]
    #[TestWith([['closes_at' => '2027-01-09T09:00:00+09:00']])]
    #[TestWith([['images' => ['x']]])]
    #[TestWith([['to' => 'direct-message']])]
    public function test_what_no_screen_takes_is_refused(array $wrong): void
    {
        $this->ask('talk-room', $this->group, $wrong)->assertHasErrors();
        $this->assertSame([0, 0], [Poll::count(), GroupMessage::count()]);
    }

    #[TestWith(['talk-room'])]
    #[TestWith(['topic'])]
    #[TestWith(['event'])]
    public function test_a_group_it_is_not_in_is_no_place(string $to): void
    {
        $place = $this->place($to, $this->group(TopicReadAccess::MembersOnly));
        $this->ask($to, $place)->assertHasErrors(['No such place — or it is not yours to write in.']);
        $this->ask($to, 999999)->assertHasErrors(['No such place — or it is not yours to write in.']);
        $this->assertSame(0, Poll::count());
    }
}
