<?php

namespace Tests\Feature\Timeline\Queries;

use App\Features\Timeline\Queries\HomeFeed;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PostsOnTimelines;
use Tests\TestCase;

class HomeFeedTest extends TestCase
{
    use PostsOnTimelines;
    use RefreshDatabase;

    public function test_it_holds_the_viewers_posts_what_friends_show_them_and_what_all_members_may_read(): void
    {
        [$viewer, $friend, $stranger, $blocker] = Member::factory()->count(4)->create()->all();
        $this->makeFriends($viewer, $friend);
        $this->makeFriends($viewer, $blocker);
        $this->block($blocker, $viewer);
        [$own, $friends, $strangers] = array_map($this->postsOf(...), [$viewer, $friend, $stranger]);
        $this->postsOf($blocker);
        $ofAll = [$friends['Members'], $friends['Open'], $strangers['Members'], $strangers['Open']];
        unset($own['reply']);

        $this->assertEqualsCanonicalizing([...array_values($own), $friends['Friends'], ...$ofAll], $this->feedIds($viewer));

        // Who has no friends reads what all members may, but for whoever blocks them.
        $alone = Member::factory()->create();
        $this->block($blocker, $alone);
        $this->assertEqualsCanonicalizing([$own['Members'], $own['Open'], ...$ofAll], $this->feedIds($alone));

        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $this->assertEqualsCanonicalizing([...array_values($own), ...$ofAll], $this->feedIds($viewer));
    }

    public function test_feed_is_ordered_newest_first_with_id_tiebreaker(): void
    {
        $member = Member::factory()->create();
        $older = $this->postFor($member, Visibility::Members, createdAt: '2026-01-01 09:00:00');
        $tieA = $this->postFor($member, Visibility::Members, createdAt: '2026-03-01 12:00:00');
        $tieB = $this->postFor($member, Visibility::Members, createdAt: '2026-03-01 12:00:00');

        $ids = $this->feedIds($member);

        // Same created_at → higher id first; the older post sorts last.
        $this->assertSame([$tieB->getKey(), $tieA->getKey(), $older->getKey()], $ids);
    }

    public function test_a_full_page_says_more_lies_beyond_it(): void
    {
        $member = Member::factory()->create();
        TimelinePost::factory()->count(25)->create(['member_id' => $member->getKey(), 'visibility' => Visibility::Members]);

        $result = (new HomeFeed)($member, perPage: 20);

        $this->assertCount(20, $result->rows);
        $this->assertTrue($result->hasOlder);
    }

    /** @return list<int> */
    private function feedIds(Member $viewer): array
    {
        return (new HomeFeed)($viewer)->rows->modelKeys();
    }
}
