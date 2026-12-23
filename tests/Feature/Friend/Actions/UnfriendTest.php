<?php

namespace Tests\Feature\Friend\Actions;

use App\Features\Friend\Actions\Unfriend;
use App\Features\Friend\Exceptions\FriendActionException;
use App\Features\Friend\Exceptions\FriendActionFailure;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UnfriendTest extends TestCase
{
    use RefreshDatabase;

    public function test_removes_both_mirror_rows_atomically(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        DB::table('friendships')->insert([
            ['member_id' => $alice->getKey(), 'friend_id' => $bob->getKey(), 'created_at' => now()],
            ['member_id' => $bob->getKey(), 'friend_id' => $alice->getKey(), 'created_at' => now()],
        ]);

        (new Unfriend)($alice, $bob);

        $this->assertDatabaseCount('friendships', 0);
    }

    public function test_works_regardless_of_argument_order(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        DB::table('friendships')->insert([
            ['member_id' => $alice->getKey(), 'friend_id' => $bob->getKey(), 'created_at' => now()],
            ['member_id' => $bob->getKey(), 'friend_id' => $alice->getKey(), 'created_at' => now()],
        ]);

        (new Unfriend)($bob, $alice);

        $this->assertDatabaseCount('friendships', 0);
    }

    public function test_a_friendship_held_from_one_side_ends_from_either(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();

        foreach ([[$alice, $bob], [$bob, $alice]] as [$member, $other]) {
            DB::table('friendships')->insert(['member_id' => $alice->getKey(), 'friend_id' => $bob->getKey(), 'created_at' => now()]);
            (new Unfriend)($member, $other);
            $this->assertDatabaseCount('friendships', 0);
        }
    }

    public function test_rejects_when_not_friends(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();

        try {
            (new Unfriend)($alice, $bob);
            $this->fail('expected FriendActionException');
        } catch (FriendActionException $e) {
            $this->assertSame(FriendActionFailure::NotFriends, $e->reason);
        }
    }

    public function test_rejects_self_unfriend(): void
    {
        $alice = Member::factory()->create();

        try {
            (new Unfriend)($alice, $alice);
            $this->fail('expected FriendActionException');
        } catch (FriendActionException $e) {
            $this->assertSame(FriendActionFailure::NotFriends, $e->reason);
        }
    }
}
