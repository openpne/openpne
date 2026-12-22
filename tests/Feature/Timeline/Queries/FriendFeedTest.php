<?php

namespace Tests\Feature\Timeline\Queries;

use App\Features\Timeline\Queries\FriendFeed;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FriendFeedTest extends TestCase
{
    use RefreshDatabase;

    // Audience composition (self + friends, no all-members tier) -----------------

    public function test_viewer_sees_their_own_posts_at_every_visibility(): void
    {
        $viewer = Member::factory()->create();
        $private = $this->postFor($viewer, Visibility::Private);
        $friends = $this->postFor($viewer, Visibility::Friends);
        $members = $this->postFor($viewer, Visibility::Members);
        $open = $this->postFor($viewer, Visibility::Open);

        $this->assertEqualsCanonicalizing(
            [$private->getKey(), $friends->getKey(), $members->getKey(), $open->getKey()],
            $this->feedIds($viewer),
        );
    }

    public function test_viewer_sees_a_friends_friends_only_post(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->makeFriends($viewer, $friend);
        $friendPost = $this->postFor($friend, Visibility::Friends);

        $this->assertContains($friendPost->getKey(), $this->feedIds($viewer));
    }

    public function test_a_friendship_ended_after_it_is_checked_drops_their_posts(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->makeFriends($viewer, $friend);
        $this->postFor($friend, Visibility::Members);
        $this->postFor($friend, Visibility::Friends);
        $ended = false;
        DB::listen(function ($query) use (&$ended, $friend) {
            if (! $ended && str_contains($query->sql, 'from '.DB::getQueryGrammar()->wrapTable('friendships')) && ! str_contains($query->sql, 'timeline_posts')) {
                $ended = true;
                DB::table('friendships')->where('member_id', $friend->getKey())->orWhere('friend_id', $friend->getKey())->delete();
            }
        });

        $this->assertSame([], $this->feedIds($viewer));
        $this->assertTrue($ended);
    }

    public function test_a_friend_made_after_the_viewer_is_found_friendless_shows_on_the_next_read(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $post = $this->postFor($friend, Visibility::Friends);
        $made = false;
        DB::listen(function ($query) use (&$made, $viewer, $friend) {
            if (! $made && str_contains($query->sql, 'from '.DB::getQueryGrammar()->wrapTable('friendships'))) {
                $made = true;
                $this->makeFriends($viewer, $friend);
            }
        });

        $this->assertSame([], $this->feedIds($viewer));
        $this->assertTrue($made);
        $this->assertSame([$post->getKey()], $this->feedIds($viewer));
    }

    public function test_a_non_friends_members_post_is_excluded_unlike_the_home_feed(): void
    {
        [$viewer, $friend, $stranger] = Member::factory()->count(3)->create()->all();
        $this->makeFriends($viewer, $friend);
        $friendMembers = $this->postFor($friend, Visibility::Members);
        $strangerMembers = $this->postFor($stranger, Visibility::Members);

        $ids = $this->feedIds($viewer);
        // A friend's all-members post is in; the stranger's is not — this is the HomeFeed difference.
        $this->assertContains($friendMembers->getKey(), $ids);
        $this->assertNotContains($strangerMembers->getKey(), $ids);
    }

    public function test_a_friends_private_post_stays_hidden(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->makeFriends($viewer, $friend);
        $private = $this->postFor($friend, Visibility::Private);

        $this->assertNotContains($private->getKey(), $this->feedIds($viewer));
    }

    // Block ---------------------------------------------------------------------

    public function test_a_post_by_a_friend_who_blocks_the_viewer_is_excluded(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->makeFriends($viewer, $friend);
        $post = $this->postFor($friend, Visibility::Friends);
        $this->block($friend, $viewer);

        $this->assertNotContains($post->getKey(), $this->feedIds($viewer));
    }

    // Top-level only ------------------------------------------------------------

    public function test_replies_are_excluded_from_the_feed(): void
    {
        $member = Member::factory()->create();
        $parent = $this->postFor($member, Visibility::Members);
        $reply = TimelinePost::factory()->replyTo($parent)->create(['member_id' => $member->getKey()]);

        $ids = $this->feedIds($member);
        $this->assertContains($parent->getKey(), $ids);
        $this->assertNotContains($reply->getKey(), $ids);
    }

    // take() + pagination -------------------------------------------------------

    public function test_take_returns_a_limited_collection_newest_first(): void
    {
        $member = Member::factory()->create();
        $older = $this->postFor($member, Visibility::Members, createdAt: '2026-01-01 09:00:00');
        $newer = $this->postFor($member, Visibility::Members, createdAt: '2026-03-01 09:00:00');

        $posts = (new FriendFeed)->take($member, 1);

        $this->assertInstanceOf(Collection::class, $posts);
        $this->assertSame([$newer->getKey()], $posts->modelKeys());
        $this->assertNotContains($older->getKey(), $posts->modelKeys());
    }

    /** Few enough rows that a friend left out, or a friend's older post put first, changes the answer. */
    public function test_take_interleaves_the_viewer_and_friends_by_time_whatever_the_limit(): void
    {
        [$viewer, $busy, $quiet, $stranger] = Member::factory()->count(4)->create()->all();
        $this->makeFriends($viewer, $busy);
        $this->makeFriends($viewer, $quiet);
        $this->postFor($stranger, Visibility::Members, createdAt: '2026-04-01 00:00:00');
        // Created out of time order, as migrated rows are, with two in one second.
        $expected = [
            6 => $this->postFor($quiet, Visibility::Friends, createdAt: '2026-01-01 09:00:00'),
            1 => $this->postFor($busy, Visibility::Members, createdAt: '2026-03-05 09:00:00'),
            0 => $this->postFor($viewer, Visibility::Private, createdAt: '2026-03-06 09:00:00'),
            4 => $this->postFor($viewer, Visibility::Members, createdAt: '2026-03-02 09:00:00'),
            3 => $this->postFor($quiet, Visibility::Open, createdAt: '2026-03-03 09:00:00'),
            2 => $this->postFor($busy, Visibility::Friends, createdAt: '2026-03-03 09:00:00'),
            5 => $this->postFor($busy, Visibility::Friends, createdAt: '2026-02-01 09:00:00'),
        ];
        $this->postFor($quiet, Visibility::Private, createdAt: '2026-03-07 09:00:00');
        ksort($expected);
        $ids = array_map(fn (TimelinePost $post): int => $post->getKey(), $expected);

        foreach (range(1, 8) as $limit) {
            $this->assertSame(array_slice($ids, 0, $limit), (new FriendFeed)->take($viewer, $limit)->modelKeys(), "limit {$limit}");
        }
    }

    /** A place taken by posts that are then dropped would leave the list short. */
    public function test_a_friend_who_blocks_the_viewer_takes_no_place_in_the_limit(): void
    {
        [$viewer, $friend, $blocker] = Member::factory()->count(3)->create()->all();
        $this->makeFriends($viewer, $friend);
        $this->makeFriends($viewer, $blocker);
        $this->block($blocker, $viewer);
        $post = $this->postFor($friend, Visibility::Members, createdAt: '2026-01-01 09:00:00');
        $this->postFor($blocker, Visibility::Members, createdAt: '2026-03-01 09:00:00');

        $this->assertSame([$post->getKey()], (new FriendFeed)->take($viewer, 1)->modelKeys());
    }

    public function test_a_friendship_ended_after_the_posts_are_chosen_drops_them(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->makeFriends($viewer, $friend);
        $this->makeFriends($viewer, Member::factory()->create());
        $this->postFor($friend, Visibility::Friends);
        $own = $this->postFor($viewer, Visibility::Private);
        $ended = false;
        DB::listen(function ($query) use (&$ended, $friend) {
            if (! $ended && str_contains($query->sql, 'union all')) {
                $ended = true;
                DB::table('friendships')->where('member_id', $friend->getKey())->orWhere('friend_id', $friend->getKey())->delete();
            }
        });

        $this->assertSame([$own->getKey()], $this->feedIds($viewer));
        $this->assertTrue($ended);
    }

    /** Given the order or the reply flag, SQLite reads the site's time axis for these few keys. */
    public function test_sqlite_reads_the_chosen_posts_by_key(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite plans without statistics, so only its plan is the same on a small table.');
        }
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        $this->makeFriends($viewer, $friend);
        TimelinePost::factory()->count(20)->create(['member_id' => $friend->getKey()]);
        DB::enableQueryLog();
        $this->feedIds($viewer);
        $query = collect(DB::getQueryLog())->firstOrFail(fn (array $entry): bool => str_contains($entry['query'], 'replies_count'));
        DB::disableQueryLog();

        $plan = collect(DB::select('EXPLAIN QUERY PLAN '.$query['query'], $query['bindings']))->pluck('detail')->implode("\n");

        $this->assertMatchesRegularExpression('/SEARCH (TABLE )?timeline_posts USING INTEGER PRIMARY KEY/', $plan);
    }

    // Helpers -------------------------------------------------------------------

    /** @return list<int> */
    private function feedIds(Member $viewer): array
    {
        return (new FriendFeed)->take($viewer, 20)->modelKeys();
    }

    private function postFor(Member $member, Visibility $visibility, ?string $createdAt = null): TimelinePost
    {
        $attrs = ['member_id' => $member->getKey(), 'visibility' => $visibility];
        if ($createdAt !== null) {
            $attrs['created_at'] = $createdAt;
        }

        return TimelinePost::factory()->create($attrs);
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }

    private function block(Member $blocker, Member $blocked): void
    {
        DB::table('member_blocks')->insert([
            'blocker_id' => $blocker->getKey(),
            'blocked_id' => $blocked->getKey(),
            'created_at' => now(),
        ]);
    }
}
