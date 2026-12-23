<?php

namespace App\Upgrade\Runner;

use App\Upgrade\ActiveMember;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceRef;
use App\Upgrade\Steps\FriendshipUpgrade;
use Illuminate\Support\Facades\DB;

/**
 * Counts the friendships OpenPNE 3 holds from one side only, which FriendshipUpgrade leaves behind:
 * MemberRelationship::setFriend() and removeFriend() saved the two rows one after the other with no
 * transaction, so a request cut short between them left one. Which of the two it was is not recorded,
 * and the half would let one member read what the other, who may have ended the friendship, shows to
 * friends. A WARN, not an abort: the two can become friends again.
 */
final class FriendPairPreflight
{
    public const W_ONE_WAY = 'W-FRIEND-ONE-WAY';

    private const SAMPLE = 5;

    public function inspect(string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $from = 'FROM '.SourceRef::table('member_relationship').' AS `member_relationship` WHERE '.implode(' AND ', [
            '`is_friend` = 1',
            'NOT '.FriendshipUpgrade::mirrored(),
            // Not an invitation's half, whose member never activated; one naming a member the source lacks counts.
            ...array_map(static fn (string $column): string => '('.ActiveMember::referenceGuard('member_relationship', $column).' OR '.ActiveMember::danglingReference('member_relationship', $column).')', (new FriendshipUpgrade)->memberRefs()),
        ]);
        $resolve = static fn (string $sql): string => (new InsertSelectCompiler)->resolveSourceRefs($sql, $sourcePrefix, $sourceDatabase);

        $count = (int) DB::scalar($resolve("SELECT COUNT(*) {$from}"));
        if ($count === 0) {
            return new PreflightReport([], []);
        }

        $pairs = array_map(
            static fn (object $row): string => "{$row->member_id_from}→{$row->member_id_to}",
            DB::select($resolve("SELECT `member_id_from`, `member_id_to` {$from} ORDER BY `member_id_from`, `member_id_to` LIMIT ".self::SAMPLE)),
        );

        return new PreflightReport([], [new Warning(self::W_ONE_WAY, self::message($count, $pairs), $count)]);
    }

    /** @param  list<string>  $pairs */
    public static function message(int $count, array $pairs): string
    {
        return "source has {$count} friendship(s) recorded from one side only (e.g. member→friend ".implode(', ', $pairs)
            .'), which are not carried; the two can become friends again here. To carry one, make `is_friend` 1 on both of their `member_relationship` rows before the upgrade.';
    }
}
