<?php

namespace Tests\Feature\Timeline\Queries;

use App\Features\Timeline\Actions\CreateReply;
use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\Features\Timeline\Queries\TagFeed;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TagFeedTest extends TestCase
{
    use RefreshDatabase;

    // Normalized lookup ---------------------------------------------------------

    public function test_an_upper_case_term_finds_the_lower_case_stored_tag(): void
    {
        $viewer = Member::factory()->create();
        $post = $this->createPost($viewer, 'shipped #tag today');

        $this->assertSame([$post->getKey()], $this->feedIds($viewer, 'TAG'));
    }

    public function test_a_full_width_term_finds_the_same_topic(): void
    {
        $viewer = Member::factory()->create();
        $post = $this->createPost($viewer, 'shipped #ＴＡＧ today');

        $this->assertSame([$post->getKey()], $this->feedIds($viewer, 'tag'));
        $this->assertSame([$post->getKey()], $this->feedIds($viewer, 'ＴＡＧ'));
    }

    public function test_an_accented_tag_is_a_different_topic(): void
    {
        $viewer = Member::factory()->create();
        $cafe = $this->createPost($viewer, 'a #cafe visit');
        $cafeAccented = $this->createPost($viewer, 'un #café aussi');

        $this->assertSame([$cafe->getKey()], $this->feedIds($viewer, 'cafe'));
        $this->assertSame([$cafeAccented->getKey()], $this->feedIds($viewer, 'café'));
    }

    public function test_a_tag_nobody_used_yields_an_empty_feed(): void
    {
        $viewer = Member::factory()->create();
        $this->createPost($viewer, 'shipped #tag today');

        $this->assertSame([], $this->feedIds($viewer, 'other'));
    }

    // Audience ------------------------------------------------------------------

    public function test_a_strangers_friends_only_post_stays_out_of_the_tag_page(): void
    {
        [$viewer, $friend, $stranger] = Member::factory()->count(3)->create()->all();
        DB::table('friendships')->insert([
            ['member_id' => $viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $viewer->getKey(), 'created_at' => now()],
        ]);
        $friends = $this->createPost($friend, 'ours #tag', Visibility::Friends);
        $strangers = $this->createPost($stranger, 'theirs #tag', Visibility::Friends);

        $ids = $this->feedIds($viewer, 'tag');
        $this->assertContains($friends->getKey(), $ids);
        $this->assertNotContains($strangers->getKey(), $ids);
    }

    public function test_a_strangers_private_post_stays_out_while_the_viewers_own_appears(): void
    {
        [$viewer, $stranger] = Member::factory()->count(2)->create()->all();
        $own = $this->createPost($viewer, 'mine #tag', Visibility::Private);
        $theirs = $this->createPost($stranger, 'theirs #tag', Visibility::Private);

        $ids = $this->feedIds($viewer, 'tag');
        $this->assertContains($own->getKey(), $ids);
        $this->assertNotContains($theirs->getKey(), $ids);
    }

    public function test_a_post_by_an_author_who_blocks_the_viewer_is_excluded(): void
    {
        [$viewer, $blocker] = Member::factory()->count(2)->create()->all();
        $post = $this->createPost($blocker, 'hello #tag');
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        $this->assertNotContains($post->getKey(), $this->feedIds($viewer, 'tag'));
    }

    // Shape ---------------------------------------------------------------------

    public function test_a_reply_carrying_the_tag_is_not_a_row(): void
    {
        $viewer = Member::factory()->create();
        $root = $this->createPost($viewer, 'no marker here');
        app(CreateReply::class)($viewer, $root, 'me too #tag');

        $this->assertSame([], $this->feedIds($viewer, 'tag'));
    }

    public function test_a_post_appears_once_however_often_it_repeats_the_tag(): void
    {
        $viewer = Member::factory()->create();
        $post = $this->createPost($viewer, '#tag and again #tag');

        $this->assertSame([$post->getKey()], $this->feedIds($viewer, 'tag'));
    }

    public function test_the_feed_is_newest_first_and_says_more_lies_beyond_it(): void
    {
        $viewer = Member::factory()->create();
        $older = $this->createPost($viewer, 'older #tag');
        $newer = $this->createPost($viewer, 'newer #tag');
        TimelinePost::query()->whereKey($older->getKey())->update(['created_at' => '2026-01-01 09:00:00']);

        $feed = (new TagFeed)($viewer, 'tag', perPage: 1);

        $this->assertSame([$newer->getKey()], $feed->rows->modelKeys());
        $this->assertTrue($feed->hasOlder);
    }

    // A window of the time axis ------------------------------------------------

    /** Reading by window is only another way to find the same posts, whoever is blocked and wherever the window ends. */
    public function test_a_window_of_the_time_axis_gives_what_reading_by_tag_gives(): void
    {
        [$owner, $friend, $blocker, $blocksOwner, $stranger] = Member::factory()->count(5)->create()->all();
        $ai = Member::factory()->aiAccount($owner)->create();
        DB::table('friendships')->insert([
            ['member_id' => $owner->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $owner->getKey(), 'created_at' => now()],
        ]);
        foreach ([[$blocker, $owner], [$blocker, $ai], [$blocksOwner, $owner]] as [$from, $to]) {
            DB::table('member_blocks')->insert(['blocker_id' => $from->getKey(), 'blocked_id' => $to->getKey(), 'created_at' => now()]);
        }
        foreach ([$stranger, $blocker, $friend, $owner, $blocksOwner, $stranger, $ai, $friend] as $i => $author) {
            foreach ([Visibility::Members, Visibility::Friends, Visibility::Private] as $j => $visibility) {
                $post = $this->createPost($author, ($i + $j) % 4 === 3 ? 'no marker' : 'some #tag', $visibility);
                if ($j === 0) {
                    app(CreateReply::class)($author, $post, 'me too #tag');
                }
                // Three to a second, and ids that do not follow the time.
                TimelinePost::query()->whereKey($post->getKey())->update(['created_at' => sprintf('2026-03-01 09:00:%02d', ($i * 5) % 8)]);
            }
        }
        $byTag = new TagFeed(manyPosts: PHP_INT_MAX);

        foreach ([$owner, $ai] as $viewer) {
            $all = $byTag($viewer, 'tag', perPage: 100)->rows;
            $this->assertNotEmpty($all);
            $this->assertEmpty(array_intersect($all->pluck('member_id')->all(), [$blocker->getKey(), $blocksOwner->getKey()]));

            foreach ([1, 2, 5, 13, 100] as $window) {
                $byWindow = new TagFeed(manyPosts: 1, window: $window);
                foreach ([1, 3, 50] as $perPage) {
                    foreach ([null, ...$all] as $row) {
                        $case = "viewer {$viewer->getKey()}, window {$window}, page of {$perPage}, before ".($row?->getKey() ?? 'nothing');
                        $cursor = $row === null ? null : StreamCursor::of($row);
                        $expected = $byTag($viewer, 'tag', $cursor, $perPage);
                        $page = $byWindow($viewer, 'tag', $cursor, $perPage);
                        $this->assertSame($expected->rows->modelKeys(), $page->rows->modelKeys(), $case);
                        $this->assertSame($expected->hasOlder, $page->hasOlder, $case);
                    }
                }
            }
        }
    }

    public function test_a_tag_in_wide_use_is_read_by_tag_only_when_the_window_falls_short(): void
    {
        $viewer = Member::factory()->create();
        foreach (['oldest #tag', 'other', 'newer #tag', 'newest #tag'] as $day => $body) {
            $post = $this->createPost($viewer, $body);
            TimelinePost::query()->whereKey($post->getKey())->update(['created_at' => sprintf('2026-01-0%d 09:00:00', $day + 1)]);
        }
        $pagesRead = function (TagFeed $feed, int $perPage) use ($viewer): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $feed($viewer, 'tag', perPage: $perPage);
            DB::disableQueryLog();

            return collect(DB::getQueryLog())
                ->filter(fn (array $entry): bool => str_contains($entry['query'], 'replies_count') || str_contains($entry['query'], 'exists (select 1'))
                ->count();
        };
        $single = $pagesRead(new TagFeed(manyPosts: PHP_INT_MAX), 1);

        $this->assertSame($single, $pagesRead(new TagFeed(manyPosts: 3, window: 2), 1), 'the window fills the page');
        $this->assertGreaterThan($single, $pagesRead(new TagFeed(manyPosts: 3, window: 2), 2), 'the window ends first');
        $this->assertSame($single, $pagesRead(new TagFeed(manyPosts: 3, window: 4), 10), 'the window holds the whole site');
        $this->assertSame($single, $pagesRead(new TagFeed(manyPosts: 4, window: 2), 2), 'the tag is on fewer posts');
    }

    // Helpers -------------------------------------------------------------------

    /** @return list<int> */
    private function feedIds(Member $viewer, string $tag): array
    {
        return (new TagFeed)($viewer, $tag)->rows->modelKeys();
    }

    private function createPost(Member $author, string $body, Visibility $visibility = Visibility::Members): TimelinePost
    {
        return app(CreateTimelinePost::class)($author, new TimelinePostFormData($body, $visibility));
    }
}
