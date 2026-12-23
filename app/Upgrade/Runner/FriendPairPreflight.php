<?php

namespace App\Upgrade\Runner;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\FriendshipUpgrade;
use Illuminate\Support\Facades\DB;

/**
 * Counts the friendships OpenPNE 3 holds from one side only: MemberRelationship::setFriend() and
 * removeFriend() saved the two rows one after the other with no transaction, so a request cut short
 * between them left one. A WARN here, and verify fails on what is still one-sided.
 */
final class FriendPairPreflight
{
    public const W_ONE_WAY = 'W-FRIEND-ONE-WAY';

    public const REMEDY = 'unfriending does not work on such a pair here; in OpenPNE 3 remove the two as friends, or make `is_friend` 1 on both of their `member_relationship` rows, before the upgrade (after one that finished, run it again with --force-restart)';

    private const SAMPLE = 5;

    public function inspect(string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $step = new FriendshipUpgrade;
        $table = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, $step->sourceTable());
        $query = static fn (string $select, string $tail = ''): string => (new InsertSelectCompiler)->compileQuery(
            $step,
            $select,
            " AND NOT EXISTS (SELECT 1 FROM {$table} AS `r` WHERE `r`.`member_id_from` = `member_relationship`.`member_id_to`"
                ." AND `r`.`member_id_to` = `member_relationship`.`member_id_from` AND `r`.`is_friend` = 1){$tail}",
            $sourcePrefix,
            $sourceDatabase,
        );

        $count = (int) DB::scalar($query('COUNT(*)'));
        if ($count === 0) {
            return new PreflightReport([], []);
        }

        $pairs = array_map(
            static fn (object $row): string => "{$row->member_id_from}→{$row->member_id_to}",
            DB::select($query('`member_id_from`, `member_id_to`', ' ORDER BY `member_id_from`, `member_id_to` LIMIT '.self::SAMPLE)),
        );

        return new PreflightReport([], [new Warning(self::W_ONE_WAY, self::message($count, $pairs), $count)]);
    }

    /** @param  list<string>  $pairs */
    public static function message(int $count, array $pairs): string
    {
        return "source has {$count} friendship(s) recorded from one side only (e.g. member→friend ".implode(', ', $pairs).'), carried as they are — '.self::REMEDY.'.';
    }
}
