<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceRef;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Counts the free areas holding HTML on the smartphone layout's screens other than its home, which
 * GadgetUpgrade drops; HomeNoticeStamp answers for the home. The layout's built-in boxes are not
 * counted: a stock install places them, and Modern draws those screens itself.
 */
final class SmartphoneAreaPreflight
{
    public const W_FREE_AREA = 'W-SMARTPHONE-FREE-AREA';

    /** OpenPNE 3 `gadget.type` => what the operator called the screen. */
    private const SCREENS = [
        'smartphoneFooterContents' => 'footer of every page',
        'smartphoneLoginContents' => 'login page',
        'smartphoneProfileContents' => 'profile',
        'smartphoneCommunityContents' => 'community',
    ];

    public function inspect(string $sourcePrefix, ?string $sourceDatabase): PreflightReport
    {
        $config = SourceRef::table('gadget_config');
        $rows = DB::select((new InsertSelectCompiler)->resolveSourceRefs(
            'SELECT `g`.`id` AS `id`, `g`.`type` AS `type`,'
            // The last row of a name, as HomeNoticeStamp reads the home's.
            ." (SELECT `c`.`value` FROM {$config} AS `c` WHERE `c`.`gadget_id` = `g`.`id` AND `c`.`name` = 'value' ORDER BY `c`.`id` DESC LIMIT 1) AS `value`"
            .' FROM '.SourceRef::table('gadget').' AS `g`'
            ." WHERE `g`.`name` = 'freeArea' AND `g`.`type` IN (".implode(', ', array_fill(0, count(self::SCREENS), '?')).')'
            .' ORDER BY `g`.`id`',
            $sourcePrefix,
            $sourceDatabase,
        ), array_keys(self::SCREENS));
        // Str::trim also cuts U+3000, &nbsp; and zero-width characters, which draw nothing.
        $rows = array_filter($rows, static fn (object $row): bool => Str::trim(html_entity_decode((string) $row->value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== '');

        if ($rows === []) {
            return new PreflightReport([], []);
        }

        $ids = [];
        foreach ($rows as $row) {
            $ids[$row->type][] = (int) $row->id;
        }

        return new PreflightReport([], [new Warning(self::W_FREE_AREA, self::message($ids), count($rows))]);
    }

    /** @param  array<string, list<int>>  $ids  gadget ids by `gadget.type` */
    public static function message(array $ids): string
    {
        $places = [];
        foreach (self::SCREENS as $type => $screen) {
            if (isset($ids[$type])) {
                $places[] = count($ids[$type])." on the {$screen} ({$type}, #".implode(', #', $ids[$type]).')';
            }
        }

        return 'source has '.array_sum(array_map(count(...), $ids)).' free area(s) with content on the smartphone layout outside its home: '.implode('; ', $places)
            .' — not copied. Phones get the Modern screens: keep a copy of the HTML before OpenPNE 3 goes, and put what is still needed in the login message or the HTML insertion settings (docs/upgrading-from-openpne3.md, stage 6).';
    }
}
