<?php

namespace Tests\Feature\Timeline\Queries;

use App\Features\Timeline\Queries\FriendFeed;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\StreamCursor;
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
            if (! $ended && $this->asksForAnyFriend($query->sql)) {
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
            if (! $made && str_contains($query->sql, 'newest_id')) {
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

    // A window of the time axis ------------------------------------------------

    /** Reading by window is only another way to find the same posts, whoever is blocked and wherever the window ends. */
    public function test_a_window_of_the_time_axis_gives_what_reading_by_author_gives(): void
    {
        [$owner, $busy, $quiet, $blocker, $blocksOwner, $stranger] = Member::factory()->count(6)->create()->all();
        $ai = Member::factory()->aiAccount($owner)->create();
        $friendAi = Member::factory()->aiAccount($busy)->create();
        foreach ([$owner, $ai] as $viewer) {
            foreach ([$busy, $quiet, $blocker, $blocksOwner, $friendAi] as $friend) {
                $this->makeFriends($viewer, $friend);
            }
            $this->block($blocker, $viewer);
        }
        $this->block($blocksOwner, $owner);
        $authors = [$busy, $stranger, $blocker, $busy, $owner, $friendAi, $blocksOwner, $stranger, $ai, $quiet, $stranger, $busy];
        foreach ($authors as $i => $author) {
            foreach ([Visibility::Members, Visibility::Friends, Visibility::Private] as $j => $visibility) {
                // Three to a second, and ids that do not follow the time.
                $post = $this->postFor($author, $visibility, createdAt: sprintf('2026-03-01 09:00:%02d', ($i * 7) % 12));
                if ($j === 0) {
                    TimelinePost::factory()->replyTo($post)->create(['member_id' => $busy->getKey()]);
                }
            }
        }
        $byAuthor = new FriendFeed(manyFriends: PHP_INT_MAX);

        foreach ([$owner, $ai] as $viewer) {
            $all = $byAuthor->take($viewer, 100);
            $hidden = [$blocker->getKey(), $blocksOwner->getKey(), $stranger->getKey()];
            $this->assertNotEmpty($all);
            $this->assertEmpty(array_intersect($all->pluck('member_id')->all(), $hidden));

            foreach ([1, 2, 5, 13, 100] as $window) {
                $byWindow = new FriendFeed(manyFriends: 1, window: $window);
                foreach ([1, 3, 50] as $perPage) {
                    $case = "viewer {$viewer->getKey()}, window {$window}, page of {$perPage}";
                    $this->assertSame($byAuthor->take($viewer, $perPage)->modelKeys(), $byWindow->take($viewer, $perPage)->modelKeys(), $case);
                    foreach ($all as $row) {
                        $cursor = StreamCursor::of($row);
                        $expected = $byAuthor($viewer, $cursor, $perPage);
                        $page = $byWindow($viewer, $cursor, $perPage);
                        $this->assertSame($expected->rows->modelKeys(), $page->rows->modelKeys(), $case);
                        $this->assertSame($expected->hasOlder, $page->hasOlder, $case);
                        $this->assertSame($byAuthor->countNewer($viewer, $cursor, $perPage), $byWindow->countNewer($viewer, $cursor, $perPage), $case);
                    }
                }
            }
        }
    }

    public function test_a_member_with_many_friends_is_read_by_author_only_when_the_window_falls_short(): void
    {
        [$viewer, $friend, $stranger] = Member::factory()->count(3)->create()->all();
        $this->makeFriends($viewer, $friend);
        $this->postFor($friend, Visibility::Members, createdAt: '2026-01-01 09:00:00');
        $this->postFor($stranger, Visibility::Members, createdAt: '2026-02-01 09:00:00');
        $this->postFor($friend, Visibility::Members, createdAt: '2026-03-01 09:00:00');
        $readsByAuthor = function (FriendFeed $feed, int $limit) use ($viewer): bool {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $feed->take($viewer, $limit);
            DB::disableQueryLog();

            return collect(DB::getQueryLog())->contains(fn (array $entry): bool => str_contains($entry['query'], 'union all'));
        };

        $this->assertFalse($readsByAuthor(new FriendFeed(manyFriends: 1, window: 2), 1));
        $this->assertTrue($readsByAuthor(new FriendFeed(manyFriends: 1, window: 2), 2));
        $this->assertFalse($readsByAuthor(new FriendFeed(manyFriends: 1, window: 3), 5));
        $this->assertTrue($readsByAuthor(new FriendFeed(manyFriends: 2, window: 3), 1));
    }

    // Helpers -------------------------------------------------------------------

    private function asksForAnyFriend(string $sql): bool
    {
        return str_starts_with($sql, 'select exists') && str_contains($sql, DB::getQueryGrammar()->wrapTable('friendships'));
    }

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
