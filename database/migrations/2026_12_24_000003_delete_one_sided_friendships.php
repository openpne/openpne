<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    // An earlier upgrade copied the halves OpenPNE 3 could leave (App\Upgrade\Runner\FriendPairPreflight). Deleted rather
    // than completed: the half lets one member read what the other shows to friends, and the other cannot see or end it.
    public function up(): void
    {
        // Read first: MySQL refuses a DELETE whose subquery reads the same table.
        $halves = DB::table('friendships as f')
            ->leftJoin('friendships as r', fn ($join) => $join->on('r.member_id', '=', 'f.friend_id')->on('r.friend_id', '=', 'f.member_id'))
            ->whereNull('r.member_id')
            ->get(['f.member_id', 'f.friend_id']);

        // Logged before the delete, at the level docs/installing.md sets, so an administrator can see afterwards which pairs went.
        foreach ($halves->chunk(500) as $chunk) {
            Log::warning('Deleting friendships held from one side only.', [
                'total' => $halves->count(),
                'pairs' => $chunk->map(fn ($half) => "{$half->member_id}->{$half->friend_id}")->values()->all(),
            ]);
        }

        foreach ($halves as $half) {
            DB::table('friendships')->where('member_id', $half->member_id)->where('friend_id', $half->friend_id)->delete();
        }
    }

    public function down(): void {}
};
