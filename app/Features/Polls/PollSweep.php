<?php

declare(strict_types=1);

namespace App\Features\Polls;

use Illuminate\Support\Facades\DB;

/**
 * No foreign key takes a poll away with its post, so every deletion of a post calls this beside its sweep of
 * the reactions, under the same locks. The options and the votes go by cascade.
 */
final class PollSweep
{
    private const CHUNK = 1000;

    /** @param  list<int>  $ids */
    public static function of(string $alias, array $ids): void
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            // Read first: an empty range deleted would lock the gap where another post's poll goes in.
            $polls = DB::table('polls')->where('pollable_type', $alias)->whereIntegerInRaw('pollable_id', $chunk)->pluck('id')->all();
            if ($polls !== []) {
                DB::table('polls')->whereIntegerInRaw('id', $polls)->delete();
            }
        }
    }
}
