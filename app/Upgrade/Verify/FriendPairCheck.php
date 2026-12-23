<?php

namespace App\Upgrade\Verify;

use Closure;
use Illuminate\Support\Facades\DB;

/** Every friendship must be there from both sides; the upgrade leaves a half OpenPNE 3 held behind. */
final class FriendPairCheck
{
    private const SAMPLE = 5;

    /**
     * @param  list<string>  $targetTables
     * @param  Closure(string, bool, string): void  $record
     */
    public function verify(array $targetTables, Closure $record): void
    {
        if (! in_array('friendships', $targetTables, true)) {
            return;
        }

        $from = 'FROM `friendships` AS `f` WHERE NOT EXISTS (SELECT 1 FROM `friendships` AS `r` WHERE `r`.`member_id` = `f`.`friend_id` AND `r`.`friend_id` = `f`.`member_id`)';
        $oneWay = (int) DB::scalar("SELECT COUNT(*) {$from}");
        $pairs = $oneWay === 0 ? [] : array_map(
            static fn (object $row): string => "{$row->member_id}→{$row->friend_id}",
            DB::select("SELECT `f`.`member_id`, `f`.`friend_id` {$from} ORDER BY `f`.`member_id`, `f`.`friend_id` LIMIT ".self::SAMPLE),
        );

        $record('friend_pairs', $oneWay === 0, $oneWay === 0
            ? 'every friendship is there from both sides'
            : "{$oneWay} friendship(s) are there from one side only (e.g. member→friend ".implode(', ', $pairs).'), which this version of the upgrade never writes; the member named first can end one by unfriending');
    }
}
