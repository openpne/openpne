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
use Tests\Concerns\PostsOnTimelines;
use Tests\TestCase;

class TagFeedTest extends TestCase
{
    use PostsOnTimelines;
    use RefreshDatabase;

    public function test_a_tag_is_found_by_its_normalized_form(): void
    {
        $viewer = Member::factory()->create();
        $tag = $this->createPost($viewer, 'shipped #tag today');
        $wide = $this->createPost($viewer, 'shipped #ＴＡＧ today');
        $twice = $this->createPost($viewer, '#tag and again #tag'); // and still one row
        $cafe = $this->createPost($viewer, 'a #cafe visit');
        $cafeAccented = $this->createPost($viewer, 'un #café aussi');
        // A reply carrying the tag is no row of its own.
        app(CreateReply::class)($viewer, $this->createPost($viewer, 'no marker here'), 'me too #tag');

        foreach (['tag', 'TAG', 'ＴＡＧ'] as $term) {
            $this->assertSame([$twice->getKey(), $wide->getKey(), $tag->getKey()], $this->feedIds($viewer, $term), $term);
        }
        $this->assertSame([$cafe->getKey()], $this->feedIds($viewer, 'cafe'));
        $this->assertSame([$cafeAccented->getKey()], $this->feedIds($viewer, 'café'));
        $this->assertSame([], $this->feedIds($viewer, 'other'));
    }

    public function test_the_page_holds_what_the_viewer_may_read(): void
    {
        [$viewer, $friend, $stranger, $blocker] = Member::factory()->count(4)->create()->all();
        $this->makeFriends($viewer, $friend);
        $this->makeFriends($viewer, $blocker);
        $this->block($blocker, $viewer);
        $ids = [];
        foreach (['own' => $viewer, 'friend' => $friend, 'stranger' => $stranger, 'blocker' => $blocker] as $who => $author) {
            foreach ([Visibility::Members, Visibility::Friends, Visibility::Private] as $visibility) {
                $ids[$who.' '.$visibility->name] = $this->createPost($author, 'hello #tag', $visibility)->getKey();
            }
        }

        $this->assertEqualsCanonicalizing(
            ['own Members', 'own Friends', 'own Private', 'friend Members', 'friend Friends', 'stranger Members'],
            array_keys(array_intersect($ids, $this->feedIds($viewer, 'tag'))),
        );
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
        $read = function (TagFeed $feed, Member $viewer, ?StreamCursor $cursor, int $perPage): array {
            $page = $feed($viewer, 'tag', $cursor, $perPage);

            return [$page->rows->modelKeys(), $page->hasOlder];
        };
        $expected = [];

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
                        // The answer by tag is the same for every window, so it is asked for once.
                        $expected[$viewer->getKey()][$perPage][(string) $cursor] ??= $read($byTag, $viewer, $cursor, $perPage);
                        $this->assertSame($expected[$viewer->getKey()][$perPage][(string) $cursor], $read($byWindow, $viewer, $cursor, $perPage), $case);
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
