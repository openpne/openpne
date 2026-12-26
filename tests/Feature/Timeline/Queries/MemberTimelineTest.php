<?php

namespace Tests\Feature\Timeline\Queries;

use App\Features\Timeline\Queries\MemberTimeline;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Concerns\PostsOnTimelines;
use Tests\TestCase;

class MemberTimelineTest extends TestCase
{
    use PostsOnTimelines;
    use RefreshDatabase;

    public function test_each_reader_gets_what_the_owner_shows_them(): void
    {
        [$owner, $friend, $other, $blocked, $blockedStranger] = Member::factory()->count(5)->create()->all();
        $this->makeFriends($owner, $friend);
        $this->makeFriends($owner, $blocked);
        $this->block($owner, $blocked);
        $this->block($owner, $blockedStranger);
        // Being blocked by another takes nothing from one's own page, and nobody else's posts are on it.
        $this->block($other, $owner);
        $posts = $this->postsOf($owner);
        $this->postsOf($friend);
        unset($posts['reply']);

        foreach ([
            'the owner' => [$owner, array_values($posts)],
            'a friend' => [$friend, [$posts['Friends'], $posts['Members'], $posts['Open']]],
            'another member' => [$other, [$posts['Members'], $posts['Open']]],
            'a friend the owner blocks' => [$blocked, []],
            'another the owner blocks' => [$blockedStranger, []],
        ] as $who => [$viewer, $expected]) {
            $this->assertEqualsCanonicalizing($expected, (new MemberTimeline)($viewer, $owner)->rows->modelKeys(), $who);
            $this->assertEqualsCanonicalizing($expected, (new MemberTimeline)->take($viewer, $owner, 10)->modelKeys(), $who);
        }
    }

    public function test_posts_are_ordered_newest_first_and_by_id_within_a_second(): void
    {
        $owner = Member::factory()->create();
        $first = $this->postFor($owner, Visibility::Members, createdAt: '2026-03-01 12:00:00');
        $older = $this->postFor($owner, Visibility::Members, createdAt: '2026-01-01');
        $second = $this->postFor($owner, Visibility::Members, createdAt: '2026-03-01 12:00:00');

        $this->assertSame([$second->getKey(), $first->getKey(), $older->getKey()], (new MemberTimeline)($owner, $owner)->rows->modelKeys());

        $newest = (new MemberTimeline)->take($owner, $owner, 1);
        $this->assertInstanceOf(Collection::class, $newest);
        $this->assertSame([$second->getKey()], $newest->modelKeys());
    }

    public function test_a_full_page_says_more_lies_beyond_it(): void
    {
        $owner = Member::factory()->create();
        TimelinePost::factory()->count(25)->create(['member_id' => $owner->getKey()]);

        $result = (new MemberTimeline)($owner, $owner, perPage: 20);

        $this->assertCount(20, $result->rows);
        $this->assertTrue($result->hasOlder);
    }
}
