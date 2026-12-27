<?php

namespace Tests\Feature\Timeline\Queries;

use App\Features\Timeline\Queries\AllMemberFeed;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Concerns\PostsOnTimelines;
use Tests\TestCase;

class AllMemberFeedTest extends TestCase
{
    use PostsOnTimelines;
    use RefreshDatabase;

    /** Unlike the home feed, which adds the viewer's own and the friends' posts at every tier. */
    public function test_it_holds_what_all_members_may_read_and_nothing_of_a_narrower_tier(): void
    {
        [$viewer, $friend, $stranger, $blocker] = Member::factory()->count(4)->create()->all();
        $this->makeFriends($viewer, $friend);
        $this->block($blocker, $viewer);
        $expected = [];
        foreach ([$viewer, $friend, $stranger] as $author) {
            $posts = $this->postsOf($author);
            array_push($expected, $posts['Members'], $posts['Open']);
        }
        $this->postsOf($blocker);

        $this->assertEqualsCanonicalizing($expected, $this->feedIds($viewer));

        // The same for who has no friends.
        $alone = Member::factory()->create();
        $this->block($blocker, $alone);
        $this->assertEqualsCanonicalizing($expected, $this->feedIds($alone));
    }

    public function test_take_returns_a_limited_collection_newest_first(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        $older = $this->postFor($author, Visibility::Members, createdAt: '2026-01-01 09:00:00');
        $newer = $this->postFor($author, Visibility::Members, createdAt: '2026-03-01 09:00:00');

        $posts = (new AllMemberFeed)->take($viewer, 1);

        $this->assertInstanceOf(Collection::class, $posts);
        $this->assertSame([$newer->getKey()], $posts->modelKeys());
        $this->assertNotContains($older->getKey(), $posts->modelKeys());
    }

    public function test_a_full_page_says_more_lies_beyond_it(): void
    {
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        TimelinePost::factory()->count(25)->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);

        $result = (new AllMemberFeed)($viewer, perPage: 20);

        $this->assertCount(20, $result->rows);
        $this->assertTrue($result->hasOlder);
    }

    /** @return list<int> */
    private function feedIds(Member $viewer): array
    {
        return (new AllMemberFeed)($viewer)->rows->modelKeys();
    }
}
