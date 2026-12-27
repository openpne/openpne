<?php

namespace Tests\Concerns;

use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Visibility;
use Illuminate\Support\Facades\DB;

/** Members, their posts and what stands between them, for the tests of what a list of posts holds. */
trait PostsOnTimelines
{
    private function postFor(Member $member, Visibility $visibility, ?string $createdAt = null): TimelinePost
    {
        $attrs = ['member_id' => $member->getKey(), 'visibility' => $visibility];
        if ($createdAt !== null) {
            $attrs['created_at'] = $createdAt;
        }

        return TimelinePost::factory()->create($attrs);
    }

    /**
     * One post at each visibility, and a reply to the one all members may read.
     *
     * @return array<string, int> the posts' ids by the name of the visibility, and the reply's as "reply"
     */
    private function postsOf(Member $member): array
    {
        $ids = [];
        foreach (Visibility::cases() as $visibility) {
            $ids[$visibility->name] = $this->postFor($member, $visibility)->getKey();
        }
        $ids['reply'] = TimelinePost::factory()->create([
            'member_id' => $member->getKey(), 'in_reply_to_id' => $ids['Members'], 'visibility' => Visibility::Members,
        ])->getKey();

        return $ids;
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
