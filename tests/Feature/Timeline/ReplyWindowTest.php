<?php

namespace Tests\Feature\Timeline;

use App\Features\Timeline\ReplyWindow;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\CommentReason;
use App\Notifications\Timeline\TimelineMentionedNotification;
use App\Notifications\Timeline\TimelineRepliedNotification;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ReplyWindowTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    private TimelinePost $post;

    /** @var list<int> the replies' ids, oldest first */
    private array $replies;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
        $this->viewer = Member::factory()->create();
        $this->post = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        // Another thread's replies between this one's: ids next to each other are not a thread's next.
        $other = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        $this->replies = [];
        for ($i = 0; $i < 2 * ReplyWindow::SIZE + 20; $i++) {
            $this->replies[] = (int) TimelinePost::factory()->replyTo($this->post)->create(['member_id' => $this->viewer->getKey()])->getKey();
            if ($i % 10 === 0) {
                TimelinePost::factory()->replyTo($other)->create(['member_id' => $this->viewer->getKey()]);
            }
        }
        $this->actingAs($this->viewer);
    }

    public function test_a_long_thread_opens_at_its_newest_replies(): void
    {
        $shown = array_slice($this->replies, -ReplyWindow::SIZE);

        $this->assertWindow($shown, "before-{$shown[0]}", null, $this->get($this->url()));
    }

    public function test_every_reply_is_reached_by_reading_earlier_ones(): void
    {
        $read = [];
        $at = null;
        do {
            $page = $this->get($this->url($at === null ? [] : ['replies' => $at]))->viewData('page');
            $read = [...array_column($page['props']['replies']['data'], 'id'), ...$read];
            $at = $page['scrollProps']['replies']['previousPage'];
        } while ($at !== null);

        $this->assertSame($this->replies, $read);
    }

    public function test_the_way_forward_from_an_old_reply_reaches_the_newest(): void
    {
        $page = $this->get($this->url(['reply' => $this->replies[0]]))->viewData('page');
        $read = array_column($page['props']['replies']['data'], 'id');
        while (($at = $page['scrollProps']['replies']['nextPage']) !== null) {
            $page = $this->get($this->url(['replies' => $at]))->viewData('page');
            $read = [...$read, ...array_column($page['props']['replies']['data'], 'id')];
        }

        $this->assertSame($this->replies, $read);
    }

    public function test_an_old_replys_address_opens_the_thread_with_it_and_a_few_before_it(): void
    {
        $asked = $this->replies[30];

        $this->get("/timeline/{$asked}")->assertRedirect($this->url(['reply' => $asked])."#timeline-{$asked}");

        $response = $this->get($this->url(['reply' => $asked]))->assertInertia(fn ($page) => $page->where('landedOn', $asked));
        $this->assertWindow(array_slice($this->replies, 20, ReplyWindow::SIZE), "before-{$this->replies[20]}", "after-{$this->replies[59]}", $response);
    }

    public function test_a_reply_near_the_end_opens_the_newest_window(): void
    {
        $shown = array_slice($this->replies, -ReplyWindow::SIZE);

        foreach ([$this->replies[count($this->replies) - 30], end($this->replies)] as $asked) {
            $this->assertWindow($shown, "before-{$shown[0]}", null, $this->get($this->url(['reply' => $asked])));
        }
    }

    public function test_a_place_whose_reply_is_gone_or_that_says_nothing_still_answers(): void
    {
        $asked = $this->replies[30];
        TimelinePost::query()->whereKey($asked)->delete();
        $this->assertContains($this->replies[31], $this->shown($this->get($this->url(['reply' => $asked]))));

        TimelinePost::query()->whereKey(array_slice($this->replies, 0, 5))->delete();
        $this->assertWindow([], null, 'after-'.($this->replies[5] - 1), $this->get($this->url(['replies' => "before-{$this->replies[5]}"])));

        $newest = array_slice($this->replies, -ReplyWindow::SIZE);
        foreach ([['reply' => 'x'], ['reply' => ['1']], ['replies' => 'before-'], ['replies' => 'around-3'], ['replies' => ['before-3']], ['replies' => 'before-'.str_repeat('9', 30)]] as $odd) {
            $this->assertSame($newest, $this->shown($this->get($this->url($odd))->assertOk()));
        }
    }

    public function test_the_thread_costs_no_more_queries_the_longer_it_is(): void
    {
        $short = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        TimelinePost::factory()->count(ReplyWindow::SIZE)->replyTo($short)->create(['member_id' => $this->viewer->getKey()]);
        $count = function (TimelinePost $post): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('timeline.show', $post))->assertOk();

            return count(DB::getQueryLog());
        };
        // The first reading looks each body over for links.
        $count($short);
        $count($this->post);

        $this->assertSame($count($short), $count($this->post));
    }

    public function test_only_the_notifications_about_replies_that_were_shown_are_read(): void
    {
        $old = $this->notified($this->replies[0]);
        $new = $this->notified(end($this->replies));

        $this->get($this->url())->assertOk();
        $this->assertSame([null, true], [$old()?->read_at, $new()->read_at !== null]);

        $this->post('/notifications/'.$old()->id.'/open')->assertRedirect($this->url(['reply' => $this->replies[0]])."#timeline-{$this->replies[0]}");
        DB::table('notifications')->update(['read_at' => null]);
        $this->get($this->url(['reply' => $this->replies[0]]))->assertOk();
        $this->assertNotNull($old()->read_at);

        // What the Classic script draws in is read like the page's own.
        DB::table('notifications')->update(['read_at' => null]);
        $this->get(route('timeline.replies', ['timelinePost' => $this->post, 'replies' => "before-{$this->replies[1]}"]))->assertOk();
        $this->assertSame([true, null], [$old()->read_at !== null, $new()->read_at]);
    }

    public function test_the_mails_link_to_the_reply(): void
    {
        $reply = TimelinePost::query()->findOrFail($this->replies[0]);
        $address = ReplyWindow::address($reply);
        foreach ([new TimelineMentionedNotification($this->viewer, $reply), new TimelineRepliedNotification($this->viewer, $reply, CommentReason::Reply)] as $mail) {
            $this->assertStringContainsString($address, (string) $mail->toMail($this->viewer)->render());
        }

        // Its author may have deleted it before the mail is read.
        TimelinePost::query()->whereKey($reply->getKey())->delete();
        $this->get(strtok($address, '#'))->assertOk();
    }

    public function test_deleting_a_reply_leaves_the_reader_where_it_stood(): void
    {
        [$old, $after] = [$this->replies[3], $this->replies[4]];
        $this->post("/timeline/delete/{$old}")->assertRedirect($this->url(['reply' => $after])."#timeline-{$after}");

        $this->post('/timeline/delete/'.$this->replies[count($this->replies) - 3])->assertRedirect($this->url());
    }

    public function test_classic_draws_the_same_window_with_a_way_each_way(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $asked = $this->replies[30];
        $html = (string) $this->get($this->url(['reply' => $asked]))->assertOk()->getContent();

        $this->assertSame(ReplyWindow::SIZE, substr_count($html, 'class="timeline-post-comment"'));
        $this->assertStringContainsString('<a name="timeline-'.$asked.'"></a>', $html);
        $this->assertStringContainsString('style="display: block" href="'.$this->url(['replies' => "before-{$this->replies[20]}"]).'"', preg_replace('/\s+/', ' ', $html));
        $this->assertStringContainsString('style="display: block" href="'.$this->url(['replies' => "after-{$this->replies[59]}"]).'"', preg_replace('/\s+/', ' ', $html));
        $this->assertLessThan(strpos($html, __('See later comments')), strpos($html, __('See earlier comments')));
    }

    public function test_the_classic_fragment_is_a_window_and_names_the_ones_beside_it(): void
    {
        $url = fn (string $at): string => route('timeline.replies', ['timelinePost' => $this->post, 'replies' => $at]);
        $first = $this->replies[2 * ReplyWindow::SIZE];
        $shown = array_slice($this->replies, ReplyWindow::SIZE, ReplyWindow::SIZE);

        $response = $this->get($url("before-{$first}"))->assertOk()
            ->assertHeader('Link', "<{$url("before-{$shown[0]}")}>; rel=\"prev\", <{$url('after-'.end($shown))}>; rel=\"next\"");
        preg_match_all('/class="timeline-post-comment" data-timeline-id="(\d+)"/', (string) $response->getContent(), $ids);
        $this->assertSame($shown, array_map(intval(...), $ids[1]));

        $this->get($url("before-{$this->replies[1]}"))->assertOk()->assertHeader('Link', "<{$url("after-{$this->replies[0]}")}>; rel=\"next\"");
    }

    /** @param  array<string, mixed>  $query */
    private function url(array $query = []): string
    {
        return route('timeline.show', ['timelinePost' => $this->post, ...$query]);
    }

    /** @return list<int> */
    private function shown(TestResponse $response): array
    {
        return array_column($response->viewData('page')['props']['replies']['data'], 'id');
    }

    /** @param  list<int>  $ids */
    private function assertWindow(array $ids, ?string $earlier, ?string $later, TestResponse $response): void
    {
        $scroll = $response->assertOk()->viewData('page')['scrollProps']['replies'];

        $this->assertSame([$ids, $earlier, $later], [$this->shown($response), $scroll['previousPage'], $scroll['nextPage']]);
    }

    /** @return \Closure(): ?object */
    private function notified(int $replyId): \Closure
    {
        $id = (string) Str::uuid();
        $this->viewer->notifications()->create([
            'id' => $id,
            'type' => TimelineRepliedNotification::class,
            'data' => ['kind' => 'timeline_replied', 'reason' => 'reply', 'replier_id' => $this->post->member_id, 'post_id' => $replyId],
        ]);

        return fn (): ?object => $this->viewer->notifications()->find($id);
    }
}
