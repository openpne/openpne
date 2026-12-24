<?php

declare(strict_types=1);

namespace Tests\Feature\Polls;

use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\BodyFormat;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use PHPUnit\Framework\Attributes\DataProvider;

class MakePollTest extends PollTestCase
{
    private Group $group;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->group = Group::factory()->create();
        $this->author = $this->memberOf($this->group);
        $this->actingAs($this->author);
    }

    /** @return array<string, array{string}> */
    public static function forms(): array
    {
        return array_combine($kinds = ['talk', 'topic', 'topicComment', 'event', 'eventComment', 'timeline', 'reply', 'diary', 'diaryComment'], array_map(static fn (string $kind): array => [$kind], $kinds));
    }

    /** @return array{string, array<string, mixed>, string} */
    private function form(string $kind): array
    {
        $group = $this->group->getKey();
        $topic = fn (): GroupTopic => GroupTopic::factory()->create(['group_id' => $group, 'member_id' => $this->author->getKey()]);
        $event = fn (): GroupEvent => GroupEvent::factory()->create(['group_id' => $group, 'member_id' => $this->author->getKey()]);
        $day = now()->addWeek()->toDateString();

        return match ($kind) {
            'talk' => ["/groups/{$group}/talk", [], 'groupMessage'],
            'topic' => ["/groups/{$group}/topics", ['name' => 'T'], 'groupTopic'],
            'topicComment' => ['/topics/'.$topic()->getKey().'/comments', [], 'groupTopicComment'],
            'event' => ["/groups/{$group}/events", ['name' => 'E', 'open_date' => $day, 'area' => 'here'], 'groupEvent'],
            'eventComment' => ['/events/'.$event()->getKey().'/comments', ['comment' => '1'], 'groupEventComment'],
            'timeline' => ['/timeline/create', ['visibility' => (string) Visibility::Members->value], 'timelinePost'],
            'reply' => ['/timeline/'.TimelinePost::factory()->for($this->author)->create(['visibility' => Visibility::Members])->getKey().'/reply', [], 'timelinePost'],
            'diary' => ['/diary/create', ['title' => 'D', 'visibility' => (string) Visibility::Members->value], 'diary'],
            'diaryComment' => ['/diary/'.Diary::factory()->for($this->author)->create(['visibility' => Visibility::Members])->getKey().'/comment/create', [], 'diaryComment'],
        };
    }

    #[DataProvider('forms')]
    public function test_every_writing_form_takes_a_poll(string $kind): void
    {
        [$url, $fields, $type] = $this->form($kind);

        $this->post($url, [...$fields, 'body' => 'Tell me', 'poll' => $this->written(multiple: '1', names: '0')])->assertSessionHasNoErrors();

        $poll = Poll::query()->with(['options', 'pollable'])->sole();
        $this->assertSame($type, $poll->pollable_type);
        $this->assertSame('Tell me', $poll->pollable->body);
        $this->assertSame(['Sat', 'Sun'], $poll->options->pluck('label')->all());
        $this->assertTrue($poll->is_multiple);
        $this->assertFalse($poll->shows_names);
    }

    #[DataProvider('forms')]
    public function test_a_post_with_no_words_has_the_question_for_its_body(string $kind): void
    {
        [$url, $fields] = $this->form($kind);

        $this->post($url, [...$fields, 'body' => ' ', 'poll' => $this->written()])->assertSessionHasNoErrors();

        $poll = Poll::query()->with('pollable')->sole();
        $this->assertSame('Which day?', $poll->pollable->body);
        $this->assertTrue($poll->shows_names);
        $this->assertFalse($poll->is_multiple);
    }

    #[DataProvider('forms')]
    public function test_a_faulty_poll_is_refused_with_its_post(string $kind): void
    {
        [$url, $fields, $type] = $this->form($kind);

        $this->postJson($url, [...$fields, 'body' => 'x', 'poll' => $this->written(options: ['Sat', ' '])])->assertJsonValidationErrors('poll.options');
        $this->postJson($url, [...$fields, 'body' => 'x', 'poll' => $this->written(question: ' ')])->assertJsonValidationErrors('poll.question');

        $this->setSnsSetting(SnsSettingKey::FeaturePollsEnabled, false);
        $this->postJson($url, [...$fields, 'body' => 'x', 'poll' => $this->written()])->assertJsonValidationErrors('poll');

        $this->assertDatabaseCount('polls', 0);
    }

    public function test_a_question_that_becomes_the_body_is_read_as_it_was_typed(): void
    {
        $fields = ['title' => 'D', 'format' => 'markdown', 'visibility' => (string) Visibility::Members->value];
        $this->post('/diary/create', [...$fields, 'body' => '', 'poll' => $this->written(question: '5*3*2 = ?')])->assertSessionHasNoErrors();
        $this->post('/diary/create', [...$fields, 'body' => '*x*', 'poll' => $this->written()])->assertSessionHasNoErrors();

        $this->assertSame([[BodyFormat::Plain, '5*3*2 = ?'], [BodyFormat::Markdown, '*x*']], Diary::query()->orderBy('id')->get()->map(fn (Diary $diary): array => [$diary->format, $diary->body])->all());
    }

    public function test_a_post_deleted_while_it_was_edited_gets_no_poll(): void
    {
        $diary = Diary::query()->findOrFail(Diary::factory()->create()->getKey());
        Diary::query()->toBase()->delete();
        CreatePoll::in($diary, new PollDraft('Which day?', ['Sat', 'Sun']));

        $this->assertDatabaseCount('polls', 0);
    }

    public function test_the_limits_of_a_poll(): void
    {
        $url = "/groups/{$this->group->getKey()}/talk";
        $refused = fn (array $poll, string $field) => $this->postJson($url, ['body' => 'x', 'poll' => $poll])->assertJsonValidationErrors($field);

        $refused($this->written(question: str_repeat('あ', 101)), 'poll.question');
        $refused($this->written(options: ['a', str_repeat('あ', 61)]), 'poll.options.1');
        $refused($this->written(options: ['a', 'b', 'a ']), 'poll.options.0');
        $refused($this->written(options: range('a', 'k')), 'poll.options');
        $refused($this->written(closes_at: now()->subMinute()->toIso8601String()), 'poll.closes_at');
        foreach (['9999-12-31T23:59-12:00', '+12025-01-01T00:00:00Z', '@253402300800', '116649-12-25T21:00'] as $tooFar) {
            $refused($this->written(closes_at: $tooFar), 'poll.closes_at');
        }
        $refused($this->written(extra: 1), 'poll');
        $this->postJson($url, ['body' => 'x', 'poll' => 'Which day?'])->assertJsonValidationErrors('poll');
        $this->postJson($url, ['body' => ['x'], 'poll' => $this->written()])->assertJsonValidationErrors('body');
        $this->postJson($url, ['body' => ' '])->assertJsonValidationErrors('body');

        $this->postJson($url, ['body' => 'x', 'poll' => $this->written(options: range('a', 'j'))])->assertCreated();
    }

    public function test_a_deadline_is_kept_as_the_instant_it_names(): void
    {
        $this->travelTo('2026-12-24 00:00:00');
        $answer = $this->postJson("/groups/{$this->group->getKey()}/talk", ['body' => 'x', 'poll' => $this->written(closes_at: '2026-12-25T21:00:00+09:00')])->assertCreated();

        $this->assertTrue(Poll::query()->sole()->closes_at->equalTo('2026-12-25T12:00:00Z'));
        $answer->assertJsonPath('poll.ended', false)->assertJsonPath('poll.question', 'Which day?')->assertJsonPath('poll.canManage', true);
    }

    public function test_an_edited_diary_topic_or_event_takes_a_poll_once(): void
    {
        $diary = Diary::factory()->for($this->author)->create(['visibility' => Visibility::Members]);
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->author->getKey()]);
        $event = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->author->getKey()]);
        $day = now()->addWeek()->toDateString();

        foreach (['first', 'second'] as $question) {
            $poll = $this->written(question: $question);
            $this->post("/diary/update/{$diary->getKey()}", ['title' => 'D', 'body' => 'x', 'visibility' => (string) Visibility::Members->value, 'poll' => $poll])->assertSessionHasNoErrors();
            $this->post("/topics/{$topic->getKey()}/edit", ['name' => 'T', 'body' => 'x', 'poll' => $poll])->assertSessionHasNoErrors();
            $this->post("/events/{$event->getKey()}/edit", ['name' => 'E', 'body' => 'x', 'open_date' => $day, 'area' => 'here', 'poll' => $poll])->assertSessionHasNoErrors();
        }

        $this->assertSame(['first', 'first', 'first'], Poll::query()->pluck('question')->all());
    }

    public function test_an_edited_timeline_post_takes_none(): void
    {
        $post = TimelinePost::factory()->for($this->author)->create(['visibility' => Visibility::Members, 'body' => 'before']);

        $this->post("/timeline/update/{$post->getKey()}", ['body' => 'after', 'poll' => $this->written()]);

        $this->assertDatabaseCount('polls', 0);
    }
}
