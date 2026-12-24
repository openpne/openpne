<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Features\Friend\Queries\ListFriends;
use App\Models\Member;
use App\Support\Database\CountAfterCut;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CountAfterCutTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_counts_the_rows_as_with_count_does(): void
    {
        [$owner, $friend, $loner] = $this->ownerAndFriends();

        $counted = CountAfterCut::load(Member::query()->findMany([$owner->id, $friend->id, $loner->id])->sortBy('id'), 'friendships');

        $this->assertSame([2, 1, 1], $counted->pluck('friendships_count')->all());
        $this->assertFalse($counted->first()->isDirty());
        $this->assertCount(0, CountAfterCut::load(Member::query()->whereKey(0)->get(), 'friendships'));
    }

    public function test_a_friend_who_withdraws_while_the_list_is_read_does_not_break_it(): void
    {
        [$owner, $friend] = $this->ownerAndFriends();
        $gone = false;
        DB::listen(function (QueryExecuted $query) use (&$gone, $friend): void {
            if (! $gone && str_contains($query->sql, 'inner join') && str_contains($query->sql, 'limit')) {
                $gone = true;
                DB::table('members')->where('id', $friend->id)->delete();
            }
        });

        $page = (new ListFriends)($owner, $owner);

        $this->assertTrue($gone);
        $this->assertSame([$friend->id => 0], $page->getCollection()->pluck('friendships_count', 'id')->only($friend->id)->all());
        $this->assertCount(2, $page);
    }

    /** @return array{Member, Member, Member} */
    private function ownerAndFriends(): array
    {
        $members = Member::factory()->count(3)->create();
        foreach ([1, 2] as $i) {
            DB::table('friendships')->insert([
                ['member_id' => $members[0]->id, 'friend_id' => $members[$i]->id, 'created_at' => now()],
                ['member_id' => $members[$i]->id, 'friend_id' => $members[0]->id, 'created_at' => now()],
            ]);
        }

        return $members->all();
    }
}
