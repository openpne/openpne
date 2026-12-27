<?php

namespace Tests\Feature\Timeline\Queries;

use App\Features\Timeline\Queries\ShowTimelinePost;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PostsOnTimelines;
use Tests\TestCase;

class ShowTimelinePostTest extends TestCase
{
    use PostsOnTimelines;
    use RefreshDatabase;

    public function test_each_reader_may_open_what_the_author_shows_them(): void
    {
        [$owner, $friend, $other, $blocked, $blockedStranger] = Member::factory()->count(5)->create()->all();
        $this->makeFriends($owner, $friend);
        $this->makeFriends($owner, $blocked);
        $this->block($owner, $blocked);
        $this->block($owner, $blockedStranger);
        $posts = $this->postsOf($owner);
        unset($posts['reply']);

        foreach ([
            'the owner' => [$owner, ['Private', 'Friends', 'Members', 'Open']],
            'a friend' => [$friend, ['Friends', 'Members', 'Open']],
            'another member' => [$other, ['Members', 'Open']],
            'a friend the owner blocks' => [$blocked, []],
            'another the owner blocks' => [$blockedStranger, []],
        ] as $who => [$viewer, $expected]) {
            $opened = array_filter($posts, fn (int $id): bool => (new ShowTimelinePost)($viewer, $id)?->getKey() === $id);
            $this->assertEqualsCanonicalizing($expected, array_keys($opened), $who);
        }
        $this->assertNull((new ShowTimelinePost)($owner, 999));
    }
}
