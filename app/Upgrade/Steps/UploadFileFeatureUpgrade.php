<?php

namespace App\Upgrade\Steps;

use App\Support\SnsSettingKey;
use App\Upgrade\Column;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\RowMatch;
use App\Upgrade\Runner\RunReport;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;
use Illuminate\Support\Facades\DB;

/**
 * Switches the upload box on where OpenPNE 3 showed opUploadFilePlugin's fMenu gadget and the plugin was
 * not switched off; the one feature step writing '1', since the unit is off by default
 * (docs/internals/feature-toggles.md, "Upgrade").
 */
class UploadFileFeatureUpgrade extends UpgradeStep
{
    public const PLUGIN = 'opUploadFilePlugin';

    protected string $source = 'gadget';

    protected string $target = 'sns_settings';

    public function columns(): array
    {
        return [
            'key' => Column::expr("'".SnsSettingKey::FeatureUploadFileEnabled->value."'"),
            'value' => Column::expr("'1'"),
        ];
    }

    public function rowMatch(): RowMatch
    {
        return new RowMatch(names: ['key'], values: ['value']);
    }

    public function filter(): ?string
    {
        // One representative row, so the write and the verify count agree however many fMenu rows a site placed.
        return '`gadget`.`id` = (SELECT MIN(`g2`.`id`) FROM '.SourceRef::table('gadget').' AS `g2`'
            ." WHERE `g2`.`type` = 'sideBannerContents' AND `g2`.`name` = 'fMenu')"
            .' AND NOT EXISTS (SELECT 1 FROM '.SourceRef::table('plugin').' AS `op3_plugin`'
            ." WHERE `op3_plugin`.`name` = '".self::PLUGIN."' AND `op3_plugin`.`is_enabled` = 0)";
    }

    public function plan(string $sourcePrefix, ?string $sourceDatabase, RunReport $report): void
    {
        $sql = 'SELECT COUNT(*) FROM '.SourceRef::table('gadget').' AS `gadget` WHERE '.$this->effectiveFilter();
        $on = (int) DB::scalar((new InsertSelectCompiler)->resolveSourceRefs($sql, $sourcePrefix, $sourceDatabase)) > 0;

        $report->line($on
            ? 'PLAN would switch the Files page on: the side banner shows the fMenu gadget and opUploadFilePlugin is not disabled.'
            : 'PLAN leaves the Files page off: no fMenu gadget in the side banner, or opUploadFilePlugin is disabled.');
    }

    public function filterColumns(): array
    {
        return ['id'];
    }

    /** The admin Features page's first save writes this key as '0', which the '1' scope leaves out. */
    public function targetFilter(): ?string
    {
        return "`key` = '".SnsSettingKey::FeatureUploadFileEnabled->value."' AND `value` = '1'";
    }
}
