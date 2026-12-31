<?php

declare(strict_types=1);

namespace Tests\Feature\Polls;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Polls\Queries\PollReader;
use App\LinkCard\LinkUrl;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\LinkCardStatus;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;

class DrawnPollTest extends PollTestCase
{
    private Group $group;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://sns.example.com']);
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, false);
        $this->group = Group::factory()->create();
        $this->author = $this->memberOf($this->group);
    }

    private function say(string $body, ?Group $in = null): GroupMessage
    {
        $group = $in ?? $this->group;
        $this->actingAs($this->author)->postJson("/groups/{$group->getKey()}/talk", ['body' => $body])->assertCreated();

        return GroupMessage::query()->latest('id')->firstOrFail();
    }

    private function url(Poll $poll): string
    {
        return "https://sns.example.com/polls/{$poll->getKey()}";
    }

    private function card(Poll $poll): int
    {
        return (int) LinkCard::create([
            'url' => $this->url($poll),
            'url_hash' => LinkUrl::hash($this->url($poll)),
            'status' => LinkCardStatus::Internal,
            'internal_context' => 'poll',
            'internal_record_id' => $poll->getKey(),
        ])->getKey();
    }

    public function test_a_guest_sees_the_counts_of_a_public_diarys_poll_and_no_names(): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, true);
        $diary = Diary::factory()->for($this->author)->create(['visibility' => Visibility::Open, 'body' => 'Which day?']);
        $poll = $this->pollIn($diary);
        $this->vote($this->author, $poll, 0)->assertOk();
        auth()->logout();

        $this->get("/diary/{$diary->getKey()}")->assertInertia(fn (Assert $page) => $page
            ->where('diary.poll.voters', 1)
            ->where('diary.poll.options.0.faces', [])
            ->where('diary.poll.needs', 'signIn')
            ->where('diary.poll.canVote', false)
            ->where('diary.poll.isAsked', true));
        $this->get("/polls/{$poll->getKey()}")->assertRedirect();
        $this->get("/polls/{$poll->getKey()}/voters")->assertRedirect('/login');
    }

    public function test_its_link_draws_the_same_poll_elsewhere(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->author->getKey(), 'name' => 'Picnic']);
        $poll = $this->pollIn($topic);
        $message = $this->say("Vote here\n".$this->url($poll));
        $this->vote($this->author, $poll, 0);

        $shown = $this->actingAs($this->author)->getJson("/groups/{$this->group->getKey()}/talk/messages")->assertOk();
        $shown->assertJsonPath('messages.0.id', $message->getKey())
            ->assertJsonPath('messages.0.poll', null)
            ->assertJsonPath('messages.0.linkCard', null)
            ->assertJsonPath('messages.0.linkedPoll.id', $poll->getKey())
            ->assertJsonPath('messages.0.linkedPoll.options.0.count', 1)
            ->assertJsonPath('messages.0.linkedPoll.canVote', true)
            ->assertJsonPath('messages.0.linkedPoll.source.place', 'Picnic');
    }

    public function test_the_answer_to_its_author_draws_it_before_any_worker_runs(): void
    {
        Queue::fake();
        $poll = $this->pollIn(GroupTopic::factory()->create(['group_id' => $this->group->getKey()]));
        $talk = "/groups/{$this->group->getKey()}/talk";
        $this->actingAs($this->author)->postJson($talk, ['body' => $this->url($poll)])->assertCreated()->assertJsonPath('linkedPoll.id', $poll->getKey());

        $message = $this->say('later');
        $this->postJson("{$talk}/messages/{$message->getKey()}/edit", ['body' => $this->url($poll)])->assertOk()->assertJsonPath('message.linkedPoll.id', $poll->getKey());

        $post = TimelinePost::factory()->for($this->author, 'member')->create();
        $this->postJson("/timeline/update/{$post->getKey()}", ['body' => $this->url($poll)])->assertOk()->assertJsonPath('post.linkedPoll.id', $poll->getKey());
        $this->postJson("/timeline/update/{$post->getKey()}", ['body' => 'no link'])->assertOk()->assertJsonPath('post.linkedPoll', null);
    }

    #[TestWith(['topics/%d/comments', 'topics/%d', 'thread.comments.0.linkedPoll.id'])]
    #[TestWith(['timeline/%d/reply', 'timeline/%d', 'replies.data.0.linkedPoll.id'])]
    #[TestWith(['diary/%d/comment/create', 'diary/%d', 'thread.comments.0.linkedPoll.id'])]
    public function test_the_page_after_a_comment_draws_it_before_any_worker_runs(string $write, string $page, string $at): void
    {
        Queue::fake();
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey()]);
        $poll = $this->pollIn($topic);
        $on = match (strtok($page, '/')) {
            'topics' => $topic,
            'timeline' => TimelinePost::factory()->for($this->author, 'member')->create(),
            default => Diary::factory()->for($this->author)->create(),
        };

        $this->actingAs($this->author)->post(sprintf("/{$write}", $on->getKey()), ['body' => $this->url($poll)])->assertRedirect()->assertSessionHasNoErrors();

        $this->get(sprintf("/{$page}", $on->getKey()))->assertInertia(fn (Assert $props) => $props->where($at, $poll->getKey()));
    }

    public function test_its_address_leads_to_the_page_its_comment_is_on(): void
    {
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey()]);
        $event = GroupEvent::factory()->create(['group_id' => $this->group->getKey()]);
        $member = $this->memberOf($this->group);
        $comment = [
            "/diary/{$diary->getKey()}" => fn (int $number) => DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'number' => $number]),
            "/topics/{$topic->getKey()}" => fn (int $number) => GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'number' => $number]),
            "/events/{$event->getKey()}" => fn (int $number) => GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'number' => $number]),
        ];

        foreach ($comment as $page => $write) {
            $poll = $this->pollIn($write(1));
            $at = fn () => $this->actingAs($member)->get("/polls/{$poll->getKey()}")->headers->get('Location');
            array_map($write, range(2, 20));
            $this->assertStringEndsWith("{$page}#poll-{$poll->getKey()}", $at());

            $write(21);
            $this->assertStringEndsWith("{$page}?page=2#poll-{$poll->getKey()}", $at());
            $this->get("{$page}?page=2")->assertOk()->assertSee('Which day?');
        }
    }

    public function test_its_link_keeps_the_original_audience(): void
    {
        $closed = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $poll = $this->pollIn(GroupTopic::factory()->create(['group_id' => $closed->getKey()]), question: 'Secret question');
        $this->say($this->url($poll));

        $answer = $this->getJson("/groups/{$this->group->getKey()}/talk/messages")->assertOk()
            ->assertJsonPath('messages.0.linkedPoll', null)->assertJsonPath('messages.0.linkCard', null);
        $this->assertStringNotContainsString('Secret question', $answer->getContent());
    }

    public function test_a_post_that_links_its_own_poll_draws_it_once(): void
    {
        $message = $this->say('first');
        $poll = $this->pollIn($message);
        $this->postJson("/groups/{$this->group->getKey()}/talk/messages/{$message->getKey()}/edit", ['body' => $this->url($poll)])->assertOk();

        $this->getJson("/groups/{$this->group->getKey()}/talk/messages")
            ->assertJsonPath('messages.0.poll.id', $poll->getKey())->assertJsonPath('messages.0.linkedPoll', null)->assertJsonPath('messages.0.linkCard', null);
    }

    public function test_switched_off_no_poll_is_drawn_and_nothing_is_lost(): void
    {
        $poll = $this->pollIn($this->say('first'));
        $this->say($this->url($poll));
        $this->vote($this->author, $poll, 0)->assertOk();

        $this->setSnsSetting(Feature::Polls->settingKey(), false);
        $this->getJson("/groups/{$this->group->getKey()}/talk/messages")->assertJsonPath('messages.0.poll', null)->assertJsonPath('messages.1.linkedPoll', null);
        $this->setSnsSetting(Feature::Polls->settingKey(), true);
        $this->getJson("/groups/{$this->group->getKey()}/talk/messages")->assertJsonPath('messages.0.poll.voters', 1)->assertJsonPath('messages.1.linkedPoll.voters', 1);
    }

    public function test_a_page_costs_the_same_however_many_polls_it_draws(): void
    {
        $diary = Diary::factory()->for($this->author)->create(['visibility' => Visibility::Members]);
        $number = 0;
        $add = function (int $count) use ($diary, &$number): void {
            foreach (range(1, $count) as $ignored) {
                $by = Member::factory()->create();
                $this->pollIn(GroupMessage::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->memberOf($this->group)->getKey()]));
                $post = TimelinePost::factory()->for($by)->create(['visibility' => Visibility::Members]);
                $poll = $this->pollIn($post);
                DB::table('poll_votes')->insert(['poll_id' => $poll->getKey(), 'poll_option_id' => $poll->options[0]->getKey(), 'member_id' => $by->getKey(), 'created_at' => now()]);
                $comment = DiaryComment::factory()->for($diary)->for($by, 'member')->create(['number' => ++$number]);
                $away = $this->pollIn($comment);
                TimelinePost::factory()->for($by)->create(['visibility' => Visibility::Members, 'link_card_id' => $this->card($away), 'link_card_synced_at' => now()]);
            }
        };
        $cost = function (string $url): int {
            $this->actingAs($this->author)->get($url)->assertOk();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            $count = count(DB::getQueryLog());
            DB::flushQueryLog();
            DB::disableQueryLog();

            return $count;
        };
        $pages = ["/groups/{$this->group->getKey()}/talk/messages", '/timeline', "/diary/{$diary->getKey()}"];

        $add(2);
        $few = array_map($cost, $pages);
        $add(6);

        $this->assertSame($few, array_map($cost, $pages));
    }

    public function test_a_very_long_thread_asks_for_its_polls_once(): void
    {
        $posts = array_map(fn (int $id): TimelinePost => (new TimelinePost)->forceFill(['id' => $id]), range(1, 1500));
        $reader = app(PollReader::class);
        array_walk($posts, fn (TimelinePost $post) => $reader->note($post));

        DB::enableQueryLog();
        foreach ($posts as $post) {
            $reader->of($post, $this->author);
        }

        $this->assertCount(1, array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'from "polls"') || str_contains($query['query'], 'from `polls`')));
    }
}
