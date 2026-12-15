<?php

namespace Tests\Feature\Timeline;

use App\Features\Timeline\Queries\HomeFeed;
use App\Features\Timeline\Queries\RowsPage;
use App\Features\Timeline\TimelineController;
use App\Models\Gadget;
use App\Models\GadgetConfig;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Services\GadgetService;
use App\Support\Feature;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TimelinePollTest extends TestCase
{
    use RefreshDatabase;

    private const FETCH = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html'];

    private const COUNT = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'classic_default']);
    }

    private function timelinePost(Member $author, string $body, string $at, Visibility $visibility = Visibility::Members): TimelinePost
    {
        return TimelinePost::factory()->create([
            'member_id' => $author->getKey(),
            'visibility' => $visibility,
            'body' => $body,
            'created_at' => Carbon::parse($at),
        ]);
    }

    private function tagged(Member $author, string $body, string $at): TimelinePost
    {
        $post = $this->timelinePost($author, $body, $at);
        DB::table('timeline_post_tags')->insert(['timeline_post_id' => $post->getKey(), 'tag' => 'op4', 'offset' => strpos($body, '#'), 'length' => 4]);

        return $post;
    }

    private function nextOf(TestResponse $response): ?string
    {
        $link = $response->headers->get('Link');

        return $link === null ? null : substr($link, 1, strpos($link, '>') - 1);
    }

    /** @return list<string> the bodies of the rows a fragment holds, in page order */
    private function bodies(TestResponse $response): array
    {
        preg_match_all('/data-timeline-id="(\d+)"/', $response->getContent(), $matches);

        return array_values(array_unique(array_map(fn (string $id): string => TimelinePost::query()->findOrFail((int) $id)->body, $matches[1])));
    }

    public function test_the_head_page_names_where_to_poll_and_a_cursor_page_does_not(): void
    {
        $viewer = Member::factory()->create();
        $head = $this->timelinePost($viewer, 'Head', '2026-12-01 10:00:00');
        $this->timelinePost($viewer, 'Older', '2026-12-01 09:00:00');

        $poll = route('timeline.index.rows', ['after' => (string) StreamCursor::of($head)]);
        $this->actingAs($viewer)->get('/timeline')->assertOk()->assertSee('data-timeline-poll="'.e($poll).'"', false);
        $this->actingAs($viewer)->get('/timeline?before='.urlencode((string) StreamCursor::of($head)))->assertOk()->assertDontSee('data-timeline-poll', false);

        $memberPoll = route('timeline.member.rows', ['member' => $viewer, 'after' => (string) StreamCursor::of($head)]);
        $this->actingAs($viewer)->get(route('timeline.member', $viewer))->assertOk()->assertSee('data-timeline-poll="'.e($memberPoll).'"', false);
    }

    public function test_an_empty_list_is_polled_from_before_every_post(): void
    {
        $viewer = Member::factory()->create();

        $response = $this->actingAs($viewer)->get(route('timeline.member', $viewer))->assertOk();
        $origin = route('timeline.member.rows', ['member' => $viewer, 'after' => (string) StreamCursor::origin()]);
        $response->assertSee('data-timeline-poll="'.e($origin).'"', false)->assertSee('id="timeline-list"', false);

        $this->timelinePost($viewer, 'First', '2026-12-01 10:00:00');
        $this->assertSame(['First'], $this->bodies($this->actingAs($viewer)->withHeaders(self::FETCH)->get($origin)->assertOk()));
    }

    public function test_a_poll_answers_the_posts_after_the_head_newest_first_and_where_to_ask_next(): void
    {
        $viewer = Member::factory()->create();
        $head = $this->timelinePost($viewer, 'Head', '2026-12-01 10:00:00');
        // Same second as the head: the id breaks the tie, as the feed's order does.
        $this->timelinePost($viewer, 'Tie', '2026-12-01 10:00:00');
        $this->timelinePost($viewer, 'Later', '2026-12-01 10:05:00');
        $newest = $this->timelinePost($viewer, 'Newest', '2026-12-01 10:06:00');
        $this->timelinePost($viewer, 'Before head', '2026-12-01 09:00:00');

        $response = $this->actingAs($viewer)->withHeaders(self::FETCH)
            ->get(route('timeline.index.rows', ['after' => (string) StreamCursor::of($head)]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(['Newest', 'Later', 'Tie'], $this->bodies($response));
        $this->assertSame(route('timeline.index.rows', ['after' => (string) StreamCursor::of($newest)]), $this->nextOf($response));

        $quiet = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->nextOf($response))->assertOk();
        $this->assertSame([], $this->bodies($quiet));
        $this->assertSame($this->nextOf($response), $this->nextOf($quiet));
    }

    public function test_a_poll_shows_only_what_the_feed_would(): void
    {
        [$viewer, $friend, $stranger, $blocker] = Member::factory()->count(4)->create()->all();
        DB::table('friendships')->insert([
            ['member_id' => $viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $viewer->getKey(), 'created_at' => now()],
        ]);
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);
        $head = $this->timelinePost($viewer, 'Head', '2026-12-01 10:00:00');
        $this->timelinePost($viewer, 'Own private', '2026-12-01 10:01:00', Visibility::Private);
        $this->timelinePost($friend, 'Friend only', '2026-12-01 10:02:00', Visibility::Friends);
        $this->timelinePost($stranger, 'Stranger friends-only', '2026-12-01 10:03:00', Visibility::Friends);
        $this->timelinePost($stranger, 'Stranger private', '2026-12-01 10:04:00', Visibility::Private);
        $this->timelinePost($stranger, 'Stranger members', '2026-12-01 10:05:00');
        $this->timelinePost($blocker, 'Blocker members', '2026-12-01 10:06:00');
        TimelinePost::factory()->replyTo($head)->create(['member_id' => $viewer->getKey(), 'body' => 'A reply', 'created_at' => Carbon::parse('2026-12-01 10:07:00')]);

        $after = (string) StreamCursor::of($head);
        $rows = $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.index.rows', ['after' => $after]))->assertOk();
        $this->assertSame(['Stranger members', 'Friend only', 'Own private'], array_values(array_diff($this->bodies($rows), ['A reply'])));
        $rows->assertDontSee('Blocker members')->assertDontSee('Stranger private')->assertDontSee('Stranger friends-only');

        $this->actingAs($viewer)->withHeaders(self::COUNT)->get(route('timeline.index.rows', ['after' => $after]))
            ->assertOk()->assertExactJson(['count' => 3, 'more' => false]);

        // The profile timeline keeps its own audience: a stranger reads only what all members may.
        $own = $this->actingAs($stranger)->withHeaders(self::COUNT)->get(route('timeline.member.rows', ['member' => $viewer, 'after' => $after]));
        $own->assertOk()->assertExactJson(['count' => 0, 'more' => false]);
    }

    public function test_a_blocked_viewer_meets_the_profile_timeline_404_before_any_cursor_is_read(): void
    {
        [$viewer, $blocker] = Member::factory()->count(2)->create()->all();
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $this->actingAs($viewer)->withHeaders(self::COUNT)->get(route('timeline.member.rows', ['member' => $blocker, 'after' => 'garbage']))->assertNotFound();
        $this->actingAs($viewer)->withHeaders(self::COUNT)->get(route('timeline.member.rows', ['member' => $viewer, 'after' => 'garbage']))->assertStatus(400);
    }

    public function test_a_cursor_the_server_never_handed_out_is_refused(): void
    {
        $viewer = Member::factory()->create();

        foreach (['garbage', '2026-12-01T10:00:00+09:00|'.'0b7b6e1e-3f4c-4a7b-9c1d-2e3f4a5b6c7d'] as $after) {
            $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.index.rows', ['after' => $after]))->assertStatus(400);
        }
        // Empty: read as absent it would answer the head, which the page already shows.
        $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.index.rows').'?after=')->assertStatus(400);
    }

    public function test_the_count_stops_at_its_cap(): void
    {
        $viewer = Member::factory()->create();
        $head = $this->timelinePost($viewer, 'Head', '2026-12-01 10:00:00');
        for ($i = 1; $i <= TimelineController::NEWER_COUNT_CAP; $i++) {
            $this->timelinePost($viewer, "New {$i}", '2026-12-01 11:00:00');
        }

        $poll = route('timeline.index.rows', ['after' => (string) StreamCursor::of($head)]);
        $this->actingAs($viewer)->withHeaders(self::COUNT)->get($poll)
            ->assertOk()->assertExactJson(['count' => TimelineController::NEWER_COUNT_CAP, 'more' => false]);

        $own = route('timeline.member.rows', ['member' => $viewer, 'after' => (string) StreamCursor::of($head)]);
        $this->actingAs($viewer)->withHeaders(self::COUNT)->get($own)
            ->assertOk()->assertExactJson(['count' => TimelineController::NEWER_COUNT_CAP, 'more' => false]);

        $this->timelinePost($viewer, 'One past the cap', '2026-12-01 11:00:00');
        $this->actingAs($viewer)->withHeaders(self::COUNT)->get($poll)
            ->assertOk()->assertExactJson(['count' => TimelineController::NEWER_COUNT_CAP, 'more' => true]);
        $this->actingAs($viewer)->withHeaders(self::COUNT)->get($own)
            ->assertOk()->assertExactJson(['count' => TimelineController::NEWER_COUNT_CAP, 'more' => true]);
    }

    public function test_a_tag_feed_polls_within_its_tag(): void
    {
        $viewer = Member::factory()->create();
        $head = $this->tagged($viewer, 'Head #op4', '2026-12-01 10:00:00');
        $tagged = $this->tagged($viewer, 'Tagged #op4', '2026-12-01 10:01:00');
        $this->timelinePost($viewer, 'Untagged', '2026-12-01 10:02:00');

        $page = $this->actingAs($viewer)->get(route('timeline.tag', ['tag' => 'op4']))->assertOk();
        $poll = route('timeline.tag.rows', ['tag' => 'op4', 'after' => (string) StreamCursor::of($tagged)]);
        $page->assertSee('data-timeline-poll="'.e($poll).'"', false);

        $rows = $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.tag.rows', ['tag' => 'op4', 'after' => (string) StreamCursor::of($head)]))->assertOk();
        $this->assertSame(['Tagged #op4'], $this->bodies($rows));
    }

    public function test_a_burst_is_taken_from_the_head_up_so_the_list_has_no_hole(): void
    {
        $viewer = Member::factory()->create();
        $head = $this->timelinePost($viewer, 'Head', '2026-12-01 10:00:00');
        for ($i = 1; $i <= 55; $i++) {
            $this->timelinePost($viewer, sprintf('New %02d', $i), Carbon::parse('2026-12-01 10:00:00')->addSeconds($i)->toDateTimeString());
        }

        $first = $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.index.rows', ['after' => (string) StreamCursor::of($head)]))->assertOk();
        $bodies = $this->bodies($first);
        $this->assertCount(50, $bodies);
        $this->assertSame('New 50', $bodies[0]);
        $this->assertSame('New 01', $bodies[49]);

        $second = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->nextOf($first))->assertOk();
        $this->assertSame(['New 55', 'New 54', 'New 53', 'New 52', 'New 51'], $this->bodies($second));
    }

    public function test_modern_hands_the_head_its_poll_url(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create();
        $head = $this->timelinePost($viewer, 'Head', '2026-12-01 10:00:00');

        $this->actingAs($viewer)->get('/timeline')->assertInertia(fn ($page) => $page
            ->where('pollUrl', route('timeline.index.rows', ['after' => (string) StreamCursor::of($head)]))
            ->etc());
        $this->actingAs($viewer)->get('/timeline?before='.urlencode((string) StreamCursor::of($head)))->assertInertia(fn ($page) => $page
            ->where('pollUrl', null)
            ->etc());
    }

    private function gadget(string $context, string $name): void
    {
        Gadget::create(['context' => $context, 'zone' => 'contents', 'name' => $name, 'sort_order' => 0]);
        app(GadgetService::class)->clearCache();
    }

    private function befriend(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }

    private function friendRowsAfter(string $at, int $id = 0): string
    {
        return route('timeline.friend.rows', ['after' => (string) new StreamCursor(CarbonImmutable::parse($at), $id)]);
    }

    public function test_the_all_and_profile_gadgets_poll_from_their_head_and_the_friend_gadget_from_a_minute_before_it_was_drawn(): void
    {
        $viewer = Member::factory()->create();
        $head = $this->timelinePost($viewer, 'Head', '2026-12-01 10:00:00');
        $this->gadget('home', 'timelineAll');
        $this->gadget('home', 'timelineFriend');
        $this->gadget('profile', 'timelineProfile');
        $after = (string) StreamCursor::of($head);
        $this->travelTo(Carbon::parse('2026-12-01 12:00:30.700'));

        $this->actingAs($viewer)->get('/')->assertOk()
            ->assertSee('data-timeline-poll="'.e(route('timeline.index.rows', ['after' => $after])).'"', false)
            ->assertSee('data-timeline-poll="'.e($this->friendRowsAfter('2026-12-01 11:59:30')).'"', false);
        $this->actingAs($viewer)->get('/member/'.$viewer->getKey())->assertOk()
            ->assertSee('data-timeline-poll="'.e(route('timeline.member.rows', ['member' => $viewer, 'after' => $after])).'"', false);
    }

    public function test_a_full_friend_gadget_polls_from_its_oldest_row_so_the_posts_its_count_left_out_stay_out(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->befriend($viewer, $friend);
        $posts = array_map(fn (int $i): TimelinePost => $this->timelinePost($friend, 'Recent '.$i, '2026-12-01 11:59:5'.$i), range(1, 7));
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'timelineFriend', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'limit', 'value' => '5']);
        app(GadgetService::class)->clearCache();
        $this->travelTo(Carbon::parse('2026-12-01 12:00:30'));

        $this->actingAs($viewer)->get('/')->assertOk()
            ->assertSee('data-timeline-poll="'.e(route('timeline.friend.rows', ['after' => (string) StreamCursor::of($posts[2])])).'"', false);

        $this->travelTo(Carbon::parse('2026-12-01 12:00:40'));
        $rows = $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.friend.rows', ['after' => (string) StreamCursor::of($posts[2])]));
        $this->assertSame(['Recent 7', 'Recent 6', 'Recent 5', 'Recent 4'], $this->bodies($rows));
        $this->assertSame(route('timeline.friend.rows', ['after' => (string) StreamCursor::of($posts[2])]), $this->nextOf($rows));
    }

    public function test_a_full_friend_gadget_whose_oldest_row_is_older_than_a_minute_polls_from_the_floor(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->befriend($viewer, $friend);
        foreach (range(1, 5) as $i) {
            $this->timelinePost($friend, 'Old '.$i, '2026-11-2'.$i.' 10:00:00');
        }
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'timelineFriend', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'limit', 'value' => '5']);
        app(GadgetService::class)->clearCache();
        $this->travelTo(Carbon::parse('2026-12-01 12:00:30'));

        $this->actingAs($viewer)->get('/')->assertOk()
            ->assertSee('data-timeline-poll="'.e($this->friendRowsAfter('2026-12-01 11:59:30')).'"', false);
    }

    public function test_a_full_friend_gadget_does_not_gain_a_post_committed_late_below_its_oldest_row(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->befriend($viewer, $friend);
        $this->timelinePost($friend, 'Shown', '2026-12-01 11:59:55');
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'timelineFriend', 'sort_order' => 0]);
        GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => 'limit', 'value' => '5']);
        foreach (range(1, 4) as $i) {
            $this->timelinePost($friend, 'Newer '.$i, '2026-12-01 11:59:5'.(5 + $i));
        }
        app(GadgetService::class)->clearCache();
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        preg_match('/data-timeline-poll="([^"]+timeline\/friend\/rows[^"]+)"/', $this->actingAs($viewer)->get('/')->assertOk()->getContent(), $poll);

        $this->timelinePost($friend, 'Late', '2026-12-01 11:59:54');
        [$arrived] = $this->followFriendPolls($viewer, html_entity_decode($poll[1]), '2026-12-01 12:00:01', 3);

        $this->assertNotContains('Late', $arrived);
    }

    public function test_the_friend_poll_shows_only_what_the_friend_gadget_would_and_moves_up_to_the_floor(): void
    {
        [$viewer, $friend, $stranger] = Member::factory()->count(3)->create()->all();
        $this->befriend($viewer, $friend);
        $this->timelinePost($friend, 'Friend members', '2026-12-01 11:59:31');
        $this->timelinePost($friend, 'Friend only', '2026-12-01 11:59:32', Visibility::Friends);
        $this->timelinePost($viewer, 'Own private', '2026-12-01 11:59:33', Visibility::Private);
        $this->timelinePost($stranger, 'Stranger members', '2026-12-01 11:59:34');
        $this->timelinePost($friend, 'Friend newest', '2026-12-01 11:59:35');
        $this->travelTo(Carbon::parse('2026-12-01 12:05:00'));

        $rows = $this->actingAs($viewer)->withHeaders(self::FETCH)
            ->get($this->friendRowsAfter('2026-12-01 11:59:30'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(['Friend newest', 'Own private', 'Friend only', 'Friend members'], $this->bodies($rows));
        $this->assertSame($this->friendRowsAfter('2026-12-01 12:04:00'), $this->nextOf($rows));
    }

    public function test_a_friend_post_committed_late_below_the_last_answers_head_is_still_read(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->befriend($viewer, $friend);
        $this->timelinePost($friend, 'Seen', '2026-12-01 12:00:20');
        $this->travelTo(Carbon::parse('2026-12-01 12:00:30'));
        $first = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->friendRowsAfter('2026-12-01 11:59:00'));
        $this->assertSame(['Seen'], $this->bodies($first));
        $this->assertSame($this->friendRowsAfter('2026-12-01 11:59:30'), $this->nextOf($first));

        $this->timelinePost($friend, 'Late', '2026-12-01 12:00:15');
        $this->timelinePost($friend, 'Later', '2026-12-01 12:01:10');
        $this->travelTo(Carbon::parse('2026-12-01 12:01:30'));
        $second = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->nextOf($first));

        $this->assertSame(['Later', 'Seen', 'Late'], $this->bodies($second));
        $this->assertSame($this->friendRowsAfter('2026-12-01 12:00:30'), $this->nextOf($second));
    }

    public function test_an_empty_friend_poll_names_the_floor(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->befriend($viewer, $friend);
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));

        $quiet = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->friendRowsAfter('2026-12-01 09:00:00'))->assertOk();

        $this->assertSame([], $this->bodies($quiet));
        $this->assertSame($this->friendRowsAfter('2026-12-01 11:59:00'), $this->nextOf($quiet));
    }

    /** @return list<TimelinePost> */
    private function friendBurst(Member $friend, int $count, string $from): array
    {
        return array_map(fn (int $i): TimelinePost => $this->timelinePost($friend, 'Burst '.$i, Carbon::parse($from)->addSeconds(intdiv($i, 2))->toDateTimeString()), range(1, $count));
    }

    /**
     * Polls along the Link headers a minute apart, as the client does.
     *
     * @return array{list<string>, string} every body that arrived, and the next URL
     */
    private function followFriendPolls(Member $viewer, string $url, string $from, int $polls): array
    {
        $arrived = [];
        foreach (range(0, $polls - 1) as $i) {
            $this->travelTo(Carbon::parse($from)->addMinutes($i));
            $rows = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($url)->assertOk();
            $arrived = [...$arrived, ...$this->bodies($rows)];
            $url = (string) $this->nextOf($rows);
        }

        return [$arrived, $url];
    }

    public function test_a_full_friend_page_goes_on_from_its_head_and_carries_where_its_window_began(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->befriend($viewer, $friend);
        $posts = $this->friendBurst($friend, RowsPage::MAX + 1, '2026-12-01 11:59:10');
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));

        $rows = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->friendRowsAfter('2026-12-01 09:00:00'));

        $this->assertCount(RowsPage::MAX, $this->bodies($rows));
        $this->assertSame(route('timeline.friend.rows', [
            'after' => (string) StreamCursor::of($posts[RowsPage::MAX - 1]),
            'floor' => (string) new StreamCursor(CarbonImmutable::parse('2026-12-01 11:59:00'), 0),
        ]), $this->nextOf($rows));
    }

    public function test_a_post_committed_late_below_a_full_page_is_read_once_the_poll_catches_up(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->befriend($viewer, $friend);
        $this->friendBurst($friend, RowsPage::MAX, '2026-12-01 11:59:30');
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $first = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->friendRowsAfter('2026-12-01 11:59:00'));
        $this->assertCount(RowsPage::MAX, $this->bodies($first));

        $this->timelinePost($friend, 'Late', '2026-12-01 11:59:20');
        [$arrived, $next] = $this->followFriendPolls($viewer, (string) $this->nextOf($first), '2026-12-01 12:01:00', 4);

        $this->assertContains('Late', $arrived);
        $this->assertSame($this->friendRowsAfter('2026-12-01 12:03:00'), $next);
    }

    public function test_a_post_committed_late_inside_a_burst_longer_than_a_page_is_read(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->befriend($viewer, $friend);
        $this->friendBurst($friend, RowsPage::MAX * 2 + 20, '2026-12-01 11:59:05');
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $first = $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->friendRowsAfter('2026-12-01 11:59:00'));
        $this->travelTo(Carbon::parse('2026-12-01 12:01:00'));
        $second = $this->actingAs($viewer)->withHeaders(self::FETCH)->get((string) $this->nextOf($first));
        $this->assertCount(RowsPage::MAX, $this->bodies($second));

        $this->timelinePost($friend, 'Late', '2026-12-01 11:59:30');
        [$arrived, $next] = $this->followFriendPolls($viewer, (string) $this->nextOf($second), '2026-12-01 12:02:00', 6);

        $this->assertContains('Late', $arrived);
        $this->assertSame($this->friendRowsAfter('2026-12-01 12:06:00'), $next);
    }

    public function test_a_friend_poll_refuses_a_floor_it_never_handed_out(): void
    {
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->friendRowsAfter('2026-12-01 09:00:00').'&floor=garbage')->assertStatus(400);
    }

    public function test_the_friend_rows_answer_only_a_poll(): void
    {
        $viewer = Member::factory()->create();

        $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.friend.rows'))->assertStatus(400);
        $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.friend.rows').'?after=')->assertStatus(400);
        $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.friend.rows', ['after' => 'garbage']))->assertStatus(400);
        $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('timeline.friend.rows', ['before' => (string) StreamCursor::origin()]))->assertStatus(400);
    }

    public function test_the_friend_poll_goes_with_the_friend_feature(): void
    {
        $viewer = Member::factory()->create();
        $this->setSnsSetting(Feature::Friend->settingKey(), false);

        $this->actingAs($viewer)->withHeaders(self::FETCH)->get($this->friendRowsAfter('2026-12-01 09:00:00'))->assertNotFound();
    }

    public function test_a_guest_cannot_poll_the_friend_feed(): void
    {
        $this->withHeaders(self::FETCH)->get($this->friendRowsAfter('2026-12-01 09:00:00'))->assertRedirect();
    }

    public function test_another_members_profile_gadget_polls_for_their_posts(): void
    {
        [$viewer, $owner] = Member::factory()->count(2)->create()->all();
        $head = $this->timelinePost($owner, 'Owner head', '2026-12-01 10:00:00');
        $this->timelinePost($viewer, 'Viewer later', '2026-12-01 11:00:00');
        $this->gadget('profile', 'timelineProfile');

        $this->actingAs($viewer)->get('/member/'.$owner->getKey())->assertOk()
            ->assertSee('data-timeline-poll="'.e(route('timeline.member.rows', ['member' => $owner, 'after' => (string) StreamCursor::of($head)])).'"', false);
    }

    public function test_an_empty_gadget_keeps_a_list_to_poll_into(): void
    {
        $viewer = Member::factory()->create();
        $this->gadget('home', 'timelineAll');
        $this->gadget('home', 'timelineFriend');
        $this->gadget('profile', 'timelineProfile');
        $origin = (string) StreamCursor::origin();

        $home = $this->actingAs($viewer)->get('/')->assertOk()
            ->assertSee('data-timeline-poll="'.e(route('timeline.index.rows', ['after' => $origin])).'"', false);
        $this->assertSame(2, substr_count($home->getContent(), '<div id="timeline-list">'));
        $this->actingAs($viewer)->get('/member/'.$viewer->getKey())->assertOk()
            ->assertSee('data-timeline-poll="'.e(route('timeline.member.rows', ['member' => $viewer, 'after' => $origin])).'"', false)
            ->assertSee('data-timeline-empty', false);
    }

    public function test_a_list_polled_from_the_origin_gets_the_newest_rows_and_one_past_a_head_the_nearest(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $oldest = $this->timelinePost($author, 'Oldest', '2026-12-01 09:00:00');
        $this->timelinePost($author, 'Middle', '2026-12-01 10:00:00');
        $this->timelinePost($author, 'Newest', '2026-12-01 11:00:00');
        $feed = app(HomeFeed::class);

        $origin = StreamCursor::tryParse((string) StreamCursor::origin());
        $this->assertNotNull($origin);
        $this->assertSame(['Newest', 'Middle'], $feed->newer($viewer, $origin, 2)->pluck('body')->all());
        $this->assertSame(['Middle'], $feed->newer($viewer, StreamCursor::of($oldest), 1)->pluck('body')->all());
    }
}
