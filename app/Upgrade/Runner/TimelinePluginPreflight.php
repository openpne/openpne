<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceRef;
use App\Upgrade\Steps\CoreActivity;
use App\Upgrade\Steps\GadgetUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\TimelinePostUpgrade;
use Illuminate\Support\Facades\DB;

/**
 * Reports what a switched-off opTimelinePlugin decides: whether the timeline comes up off with posts
 * behind it, and which plugin boxes are left behind where core's activity keeps it on.
 */
final class TimelinePluginPreflight
{
    public const W_OFF_WITH_POSTS = 'W-TIMELINE-OFF-WITH-POSTS';

    public const W_PLUGIN_GADGET = 'W-TIMELINE-PLUGIN-GADGET';

    public function inspect(string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $count = static fn (string $table, string $where): int => (int) DB::scalar((new InsertSelectCompiler)->resolveSourceRefs(
            'SELECT COUNT(*) FROM '.SourceRef::table($table)." AS `{$table}` WHERE {$where}",
            $sourcePrefix,
            $sourceDatabase,
        ));

        if ($count('plugin', "`name` = '".PluginFeatureUpgrade::TIMELINE_PLUGIN."' AND `is_enabled` = 0") === 0) {
            return new PreflightReport([], []);
        }

        if ($count('plugin', "`name` = '".PluginFeatureUpgrade::TIMELINE_PLUGIN."' AND ".CoreActivity::placedClause()) === 0) {
            $posts = $count('activity_data', (string) (new TimelinePostUpgrade)->effectiveFilter());

            return new PreflightReport([], $posts === 0 ? [] : [new Warning(self::W_OFF_WITH_POSTS, self::offMessage($posts), $posts)]);
        }

        $gadgets = $count('gadget', GadgetUpgrade::portedTypeClause().' AND '.CoreActivity::hiddenPluginGadgetClause());

        return new PreflightReport([], $gadgets === 0 ? [] : [new Warning(self::W_PLUGIN_GADGET, self::gadgetMessage($gadgets), $gadgets)]);
    }

    public static function offMessage(int $posts): string
    {
        return "opTimelinePlugin is disabled and no activity box or activity link is placed, so the timeline comes up switched off with {$posts} post(s) migrated behind it"
            .' — if members still read or wrote activities, switch it on under Settings > Feature settings.';
    }

    public static function gadgetMessage(int $gadgets): string
    {
        return "source has {$gadgets} timeline gadget(s) of the disabled opTimelinePlugin, which OpenPNE 3 did not show; not copied, since the timeline stays on for the activity box or link the site placed.";
    }
}
