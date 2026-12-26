<?php

declare(strict_types=1);

namespace Tests\Feature\Timeline;

use App\Features\Timeline\Queries\FriendFeed;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FriendTimelinePageTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    private Member $friend;

    private Member $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->viewer, $this->friend, $this->stranger] = Member::factory()->count(3)->create()->all();
        $this->befriend($this->friend);
    }

    public function test_modern_shows_the_viewer_and_friends_and_no_one_else(): void
    {
        $own = $this->posted($this->viewer, '2026-12-01 09:00:00', Visibility::Private);
        $friends = $this->posted($this->friend, '2026-12-01 10:00:00', Visibility::Friends);
        $this->posted($this->stranger, '2026-12-01 11:00:00');

        $this->surface('modern_default')->get('/timeline/friend')->assertOk()->assertInertia(fn ($page) => $page
            ->component('timeline/index')
            ->where('variant', 'friends')
            ->where('posts.data', fn ($rows) => $rows->pluck('id')->all() === [$friends->getKey(), $own->getKey()])
            ->where('headUrl', null)
            ->where('pollUrl', route('timeline.friend.rows', ['after' => (string) StreamCursor::of($friends)]))
            ->etc());
        $this->get('/timeline')->assertInertia(fn ($page) => $page->where('variant', 'all')->has('posts.data', 3)->etc());
    }

    public function test_the_pages_cover_every_post_once_across_ties_and_out_of_order_ids(): void
    {
        $quiet = Member::factory()->create();
        $this->befriend($quiet);
        $times = ['2026-12-01 10:00:00', '2026-12-01 10:00:00', '2026-12-01 09:00:00', '2026-12-01 11:00:00', '2026-12-01 10:00:00', '2026-11-01 00:00:00', '2026-12-01 10:00:01'];
        foreach ($times as $i => $at) {
            $this->posted([$this->friend, $this->viewer, $quiet][$i % 3], $at);
            $this->posted($this->stranger, $at);
        }
        $expected = TimelinePost::query()->where('member_id', '!=', $this->stranger->getKey())->orderByDesc('created_at')->orderByDesc('id')->pluck('id')->all();

        foreach ([1, 2, 3, 7, 8] as $perPage) {
            $seen = [];
            $before = null;
            do {
                $page = (new FriendFeed)($this->viewer, $before, $perPage);
                $this->assertNotEmpty($page->rows, "per page {$perPage}: older posts were promised");
                $seen = [...$seen, ...$page->rows->modelKeys()];
                $before = $page->olderCursor();
            } while ($before !== null);

            $this->assertSame($expected, $seen, "per page {$perPage}");
        }
    }

    public function test_the_modern_poll_counts_friends_posts_after_the_head(): void
    {
        $head = $this->posted($this->friend, '2026-12-01 10:00:00');
        $this->posted($this->friend, '2026-12-01 10:00:00');
        $this->posted($this->friend, '2026-12-01 10:01:00', Visibility::Friends);
        $this->posted($this->friend, '2026-12-01 10:02:00', Visibility::Private);
        $this->posted($this->stranger, '2026-12-01 10:03:00');

        $this->actingAs($this->viewer)
            ->getJson(route('timeline.friend.rows', ['after' => (string) StreamCursor::of($head)]))
            ->assertOk()
            ->assertExactJson(['count' => 2, 'more' => false]);
        $this->getJson(route('timeline.friend.rows', ['after' => (string) StreamCursor::origin()]))->assertExactJson(['count' => 3, 'more' => false]);
    }

    public function test_classic_draws_the_page_under_its_own_heading_with_the_rows_route_behind_load_more(): void
    {
        $this->travelTo('2026-12-01 12:00:00');
        foreach (range(1, 21) as $i) {
            $this->posted($this->friend, sprintf('2026-11-%02d 10:00:00', $i));
        }
        $this->posted($this->stranger, '2026-11-30 10:00:00', body: 'from a stranger');

        $page = $this->surface('classic_default')->get('/timeline/friend')->assertOk()
            ->assertSee(__('%Activity% of %Friend%'))
            ->assertSee('id="homeFriendTimeline"', false)
            ->assertSee('<body id="page_friend_showActivity"', false)
            ->assertSee('name="return_to" value="friend"', false)
            ->assertSee('data-timeline-poll="'.e(route('timeline.friend.rows', ['after' => (string) FriendFeed::pollFloor()])).'"', false)
            ->assertDontSee('from a stranger');

        $this->assertSame(1, preg_match('/data-next-url="([^"]+)"/', (string) $page->getContent(), $next));
        $rows = $this->get(html_entity_decode($next[1]))->assertOk()->assertHeaderMissing('Link');
        $this->assertSame(1, substr_count((string) $rows->getContent(), '<div class="timeline-post"'));
    }

    public function test_a_post_made_on_the_classic_page_returns_to_it(): void
    {
        $this->surface('classic_default')
            ->post('/timeline/create', ['body' => 'hello', 'visibility' => (string) Visibility::Members->value, 'return_to' => 'friend'])
            ->assertRedirect(route('timeline.friend'));
    }

    public function test_a_post_from_a_page_open_when_the_friend_unit_went_off_lands_on_everyones_timeline(): void
    {
        $this->setSnsSetting(Feature::Friend->settingKey(), false);

        $this->surface('classic_default')
            ->post('/timeline/create', ['body' => 'hello', 'visibility' => (string) Visibility::Members->value, 'return_to' => 'friend'])
            ->assertRedirect(route('timeline.index'));
        $this->post('/timeline/create', ['body' => 'kept', 'visibility' => (string) Visibility::Friends->value, 'return_to' => 'friend'])
            ->assertRedirect(route('timeline.index'))
            ->assertSessionHasErrors('visibility')
            ->assertSessionHasInput('body', 'kept');
    }

    public function test_it_goes_with_the_friend_unit(): void
    {
        $this->setSnsSetting(Feature::Friend->settingKey(), false);

        $this->surface('modern_default')->get('/timeline/friend')->assertNotFound();
    }

    private function surface(string $mode): self
    {
        config(['openpne.surface_mode' => $mode]);

        return $this->actingAs($this->viewer);
    }

    private function befriend(Member $friend): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $this->viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $this->viewer->getKey(), 'created_at' => now()],
        ]);
    }

    private function posted(Member $author, string $at, Visibility $visibility = Visibility::Members, string $body = 'post'): TimelinePost
    {
        return TimelinePost::factory()->create(['member_id' => $author->getKey(), 'created_at' => $at, 'visibility' => $visibility, 'body' => $body]);
    }
}
