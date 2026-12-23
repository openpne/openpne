<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Features\Friend\Actions\AcceptFriendRequest;
use App\Features\Friend\Actions\SendFriendRequest;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DeleteOneSidedFriendshipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_halves_go_and_the_two_can_become_friends_again(): void
    {
        [$a, $b, $c] = Member::factory()->count(3)->create()->all();
        foreach ([[$a, $b], [$b, $a], [$a, $c]] as [$member, $friend]) {
            DB::table('friendships')->insert(['member_id' => $member->id, 'friend_id' => $friend->id, 'created_at' => now()]);
        }

        Log::spy();
        (require database_path('migrations/2026_12_24_000003_delete_one_sided_friendships.php'))->up();

        Log::shouldHaveReceived('warning')->once()->with('Deleting friendships held from one side only.', [
            'total' => 1,
            'pairs' => ["{$a->id}->{$c->id}"],
        ]);
        $this->assertDatabaseCount('friendships', 2);
        $this->assertTrue($a->isFriendsWith($b) && $b->isFriendsWith($a));

        app(SendFriendRequest::class)($c, $a);
        app(AcceptFriendRequest::class)($a, $c);
        $this->assertDatabaseCount('friendships', 4);
    }
}
