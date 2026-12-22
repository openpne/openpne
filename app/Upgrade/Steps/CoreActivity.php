<?php

declare(strict_types=1);

namespace App\Upgrade\Steps;

use App\Upgrade\SourceRef;

/**
 * SQL over the OpenPNE 3 source telling a site that ran on core's own activity with opTimelinePlugin
 * switched off from one that had no timeline. Core drew it from an activity box or a navigation link,
 * neither of which a stock install placed, so either one is the operator's choice to show it.
 */
final class CoreActivity
{
    /** Core's boxes, in any context: the feature-phone homes and profiles offered them too. */
    private const GADGETS = ['activityBox', 'allMemberActivityBox'];

    /** opTimelinePlugin's boxes with an OpenPNE 4 kind; OpenPNE 3 drew none of them while it was off. */
    private const PLUGIN_GADGETS = ['timelineAll', 'timelineFriend', 'timelineProfile'];

    public static function placedClause(): string
    {
        return '(EXISTS (SELECT 1 FROM '.SourceRef::table('gadget').' AS `op3_box` WHERE `op3_box`.`name` IN ('.self::quoted(self::GADGETS).'))'
            .' OR EXISTS (SELECT 1 FROM '.SourceRef::table('navigation').' AS `op3_nav`'
            ." WHERE `op3_nav`.`uri` LIKE '%/showActivity%' OR `op3_nav`.`uri` LIKE '%/showAllMemberActivity%'))";
    }

    /**
     * SQL boolean over a `gadget` row: a plugin box that stayed behind on a site whose timeline stays on
     * for core's activity. Copied, it would appear on a home OpenPNE 3 did not draw it on.
     */
    public static function hiddenPluginGadgetClause(): string
    {
        return '(`name` IN ('.self::quoted(self::PLUGIN_GADGETS).')'
            .' AND EXISTS (SELECT 1 FROM '.SourceRef::table('plugin')." AS `op3_plugin` WHERE `op3_plugin`.`name` = '".PluginFeatureUpgrade::TIMELINE_PLUGIN."' AND `op3_plugin`.`is_enabled` = 0)"
            .' AND '.self::placedClause().')';
    }

    /** @param list<string> $names */
    private static function quoted(array $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => "'{$name}'", $names));
    }
}
