<?php

namespace App\Upgrade\Runner;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceRef;
use App\Upgrade\Steps\GroupUpgrade;
use Illuminate\Support\Facades\DB;

/**
 * Counts the communities whose pending admin hand-over GroupUpgrade drops because an earlier admin made
 * it. A WARN, not an abort: the sitting admin can make the request again.
 */
final class AdminRequestPreflight
{
    public const W_EARLIER_ADMIN = 'W-ADMIN-REQUEST-EARLIER-ADMIN';

    private const SAMPLE = 5;

    public function inspect(string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $from = 'FROM '.SourceRef::table('community_member_position').' `community_member_position` WHERE '.GroupUpgrade::droppedAdminRequestRowSelector();
        $resolve = fn (string $sql): string => (new InsertSelectCompiler)->resolveSourceRefs($sql, $sourcePrefix, $sourceDatabase);

        $count = (int) DB::scalar($resolve("SELECT COUNT(*) {$from}"));
        if ($count === 0) {
            return new PreflightReport([], []);
        }

        $ids = array_map(
            static fn (object $r): int => (int) $r->community_id,
            DB::select($resolve("SELECT `community_member_position`.`community_id` AS `community_id` {$from} ORDER BY `community_member_position`.`community_id` LIMIT ".self::SAMPLE)),
        );

        return new PreflightReport([], [new Warning(self::W_EARLIER_ADMIN, self::message($count, $ids), $count)]);
    }

    /** @param  list<int>  $communityIds */
    public static function message(int $communities, array $communityIds): string
    {
        return "source has {$communities} community(ies) whose pending admin hand-over row is older than every admin row, which suggests an earlier admin made it (e.g. community ids ".implode(', ', $communityIds)
            .') — OpenPNE 3 does not record who made a request, so this goes by row order and a request pending since before OpenPNE 3.3.1 may be the current admin\'s; it is not carried, and the current admin can make the request again.';
    }
}
