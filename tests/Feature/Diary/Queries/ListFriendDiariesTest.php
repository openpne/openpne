<?php

namespace Tests\Feature\Diary\Queries;

use App\Features\Diary\Queries\ListFriendDiaries;
use App\Models\Diary;
use App\Models\Member;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ListFriendDiariesTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_friends_diaries_up_to_friend_visibility(): void
    {
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($viewer, $friend);
        $this->createDiaryFor($friend, Visibility::Open);
        $this->createDiaryFor($friend, Visibility::Members);
        $this->createDiaryFor($friend, Visibility::Friends);
        $this->createDiaryFor($friend, Visibility::Private);

        $result = (new ListFriendDiaries)($viewer);

        // Open + Members + Friends, but not the friend's Private diary.
        $this->assertSame(3, $result->rows->count());
    }

    public function test_excludes_non_friends_diaries(): void
    {
        $viewer = Member::factory()->create();
        $stranger = Member::factory()->create();
        $this->createDiaryFor($stranger, Visibility::Members);

        $this->assertSame(0, (new ListFriendDiaries)($viewer)->rows->count());
    }

    public function test_is_empty_without_friends(): void
    {
        $viewer = Member::factory()->create();
        $this->createDiaryFor($viewer, Visibility::Members);

        $this->assertSame(0, (new ListFriendDiaries)($viewer)->rows->count());
    }

    public function test_excludes_a_friend_who_blocks_the_viewer(): void
    {
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($viewer, $friend);
        $this->createDiaryFor($friend, Visibility::Members);
        DB::table('member_blocks')->insert([
            'blocker_id' => $friend->getKey(),
            'blocked_id' => $viewer->getKey(),
            'created_at' => now(),
        ]);

        $this->assertSame(0, (new ListFriendDiaries)($viewer)->rows->count());
    }

    public function test_orders_by_created_at_descending(): void
    {
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($viewer, $friend);
        $first = $this->createDiaryFor($friend, Visibility::Members, createdAt: '2026-01-01');
        $second = $this->createDiaryFor($friend, Visibility::Members, createdAt: '2026-03-01');

        $result = (new ListFriendDiaries)($viewer);

        $this->assertSame($second->getKey(), $result->rows[0]->getKey());
        $this->assertSame($first->getKey(), $result->rows[1]->getKey());
    }

    public function test_take_caps_the_result_and_returns_a_plain_collection(): void
    {
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($viewer, $friend);
        Diary::factory()->count(4)->create(['member_id' => $friend->getKey(), 'visibility' => Visibility::Members]);

        // take() returns an unpaginated collection capped at the limit (no ?page= to read).
        $result = (new ListFriendDiaries)->take($viewer, 2);

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertCount(2, $result);
    }

    public function test_a_window_of_the_time_axis_gives_what_reading_by_author_gives(): void
    {
        [$owner, $friend, $blocksOwner, $stranger] = Member::factory()->count(4)->create()->all();
        $viewer = Member::factory()->aiAccount($owner)->create();
        $this->makeFriends($viewer, $friend);
        $this->makeFriends($viewer, $blocksOwner);
        DB::table('member_blocks')->insert(['blocker_id' => $blocksOwner->getKey(), 'blocked_id' => $owner->getKey(), 'created_at' => now()]);
        foreach ([$friend, $stranger, $blocksOwner, $friend, $viewer, $stranger, $stranger, $friend] as $i => $author) {
            foreach ([Visibility::Members, Visibility::Friends, Visibility::Private] as $visibility) {
                $this->createDiaryFor($author, $visibility, createdAt: sprintf('2026-03-01 09:00:%02d', ($i * 5) % 8));
            }
        }
        $byAuthor = new ListFriendDiaries(manyFriends: PHP_INT_MAX);
        $all = $byAuthor->take($viewer, 100);
        $this->assertSame([$friend->getKey()], $all->pluck('member_id')->unique()->values()->all());
        $this->assertCount(6, $all);

        foreach ([1, 2, 5, 11, 100] as $window) {
            $byWindow = new ListFriendDiaries(manyFriends: 1, window: $window);
            foreach ([1, 2, 50] as $perPage) {
                $case = "window {$window}, page of {$perPage}";
                $this->assertSame($byAuthor->take($viewer, $perPage)->modelKeys(), $byWindow->take($viewer, $perPage)->modelKeys(), $case);
                foreach ([null, ...$all->map(fn (Diary $diary) => StreamCursor::of($diary))] as $cursor) {
                    $expected = $byAuthor($viewer, $cursor, $perPage);
                    $page = $byWindow($viewer, $cursor, $perPage);
                    $this->assertSame($expected->rows->modelKeys(), $page->rows->modelKeys(), $case);
                    $this->assertSame($expected->hasOlder, $page->hasOlder, $case);
                }
            }
        }
    }

    private function createDiaryFor(Member $member, Visibility $visibility, ?string $createdAt = null): Diary
    {
        $attrs = ['member_id' => $member->getKey(), 'visibility' => $visibility];
        if ($createdAt !== null) {
            $attrs['created_at'] = $createdAt;
        }

        return Diary::factory()->create($attrs);
    }

    private function makeFriends(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }
}
