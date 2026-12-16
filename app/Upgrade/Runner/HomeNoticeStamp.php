<?php

declare(strict_types=1);

namespace App\Upgrade\Runner;

use App\Services\GadgetService;
use App\Services\SnsSettingService;
use App\Support\ConvertedOperatorHtml;
use App\Support\MarkdownText;
use App\Support\OperatorContentConversion;
use App\Support\OperatorHtmlMarkdown;
use App\Support\SnsSettingKey;
use App\Upgrade\InsertSelectCompiler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes only over an absent or blank row: saving the Home & notice settings page writes '' for an
 * untouched notice, and a completed site never reaches this. The smartphone home's boxes, where
 * chosen() takes them, win over the PC home's top ones: phones are served Modern, and those are
 * what a phone member read.
 */
final class HomeNoticeStamp
{
    public const W_NOT_COPIED = 'W-HOME-NOTICE-NOT-COPIED';

    public const W_TOO_LARGE = 'W-HOME-NOTICE-TOO-LARGE';

    public const W_FROM_SMARTPHONE = 'W-HOME-NOTICE-FROM-SMARTPHONE';

    public const W_MARKUP_DROPPED = 'W-HOME-NOTICE-MARKUP-DROPPED';

    private const GADGET = 'informationBox';

    private const ZONE = 'top';

    private const SMARTPHONE_TYPE = 'smartphoneContents';

    private const SMARTPHONE_GADGETS = ['freeArea', 'informationBox'];

    public function plan(string $sourcePrefix, ?string $sourceDatabase, RunReport $report): void
    {
        $phone = self::chosen($this->smartphoneBoxes($sourcePrefix, $sourceDatabase));
        if ($phone === []) {
            $report->line('PLAN would copy the home\'s top information boxes into home_notice if it is blank (the Modern home shows it on top).');

            return;
        }

        $bytes = strlen(self::phoneNotice($phone));
        $report->line($bytes > SnsSettingKey::HomeNotice->maxBytes()
            ? 'PLAN would copy nothing into home_notice: the smartphone home\'s boxes ('.self::names($phone).") come to {$bytes} bytes as Markdown, over the home notice's ".SnsSettingKey::HomeNotice->maxBytes().'.'
            : 'PLAN would copy the smartphone home\'s boxes ('.self::names($phone).') into home_notice if it is blank (the Modern home shows it on top), not the home\'s top information boxes.');
    }

    /** @param list<string> $targetTables this run's step target tables */
    public function run(array $targetTables, string $sourcePrefix, ?string $sourceDatabase, RunReport $report): void
    {
        if (! in_array('gadget_configs', $targetTables, true)) {
            return;
        }

        app(SnsSettingService::class)->clearCache();
        $shown = app(GadgetService::class)->activeZones('home');

        $top = [];
        $topIds = [];
        $left = [];
        foreach ($this->boxes() as $box) {
            $markdown = trim(OperatorHtmlMarkdown::convert((string) $box->value)->markdown);
            if (self::blank($markdown)) {
                continue;
            }
            if ($box->zone === self::ZONE && in_array(self::ZONE, $shown, true)) {
                $top[] = $markdown;
                $topIds[(int) $box->id] = true;
            } else {
                $left[] = "#{$box->id} {$box->zone}".(in_array($box->zone, $shown, true) ? '' : ', which the home layout does not show');
            }
        }

        $boxes = $this->smartphoneBoxes($sourcePrefix, $sourceDatabase);
        $phone = self::chosen($boxes);

        if ($left !== []) {
            $report->warning(new Warning(
                self::W_NOT_COPIED,
                count($left).' information box(es) on the home not copied to the Modern home notice: '.implode('; ', $left).'.',
                count($left),
            ));
        }

        $key = SnsSettingKey::HomeNotice->value;
        $current = DB::table('sns_settings')->where('key', $key)->value('value');
        if ($current !== null && trim($current) !== '') {
            return;
        }

        // Whether or not a notice is written: OpenPNE 4 keeps no other copy of a phone box's HTML.
        $lossy = array_values(array_filter($boxes, static fn (array $box): bool => $box['converted']->isLossy()));
        if ($lossy !== []) {
            $report->warning(new Warning(
                self::W_MARKUP_DROPPED,
                count($lossy).' smartphone home box(es) hold markup the Modern home notice cannot carry: '.implode('; ', array_map(self::losses(...), $lossy)).'.',
                count($lossy),
            ));
        }

        $notice = $phone !== [] ? self::phoneNotice($phone) : implode("\n\n", $top);
        if ($notice === '') {
            return;
        }

        $origin = $phone !== [] ? 'The smartphone home\'s boxes ('.self::names($phone).')' : 'The home\'s top information boxes';
        if (strlen($notice) > SnsSettingKey::HomeNotice->maxBytes()) {
            $report->warning(new Warning(
                self::W_TOO_LARGE,
                $origin.' come to '.strlen($notice).' bytes as Markdown, over the home notice\'s '.SnsSettingKey::HomeNotice->maxBytes().'; not copied.',
            ));

            return;
        }

        $written = $current === null
            ? DB::table('sns_settings')->insertOrIgnore(['key' => $key, 'value' => $notice])
            : DB::table('sns_settings')->where('key', $key)->where('value', $current)->update(['value' => $notice]);

        app(SnsSettingService::class)->clearCache();

        if ($written === 0) {
            return;
        }

        if ($phone !== [] && $topIds !== []) {
            $report->warning(new Warning(
                self::W_FROM_SMARTPHONE,
                'The Modern home notice was copied from the smartphone home ('.self::names($phone).'), not from the '.count($topIds).' information box(es) at the top of the home (#'.implode(', #', array_keys($topIds)).'), which Classic still shows.',
                count($topIds),
            ));
        }

        $report->nextStep($phone !== []
            ? 'The smartphone home\'s boxes were copied to the Modern home notice, which is edited on the Home & notice settings page.'
            : 'The home\'s top information boxes were copied to the Modern home notice; from now on the two are separate, and the Modern one is edited on the Home & notice settings page.');
    }

    /** @return list<object{id: int, zone: string, value: string|null}> by `sort_order` as Classic draws them, with `id` settling ties Classic leaves to the database */
    private function boxes(): array
    {
        return DB::table('gadgets')
            ->leftJoin('gadget_configs', function ($join): void {
                $join->on('gadget_configs.gadget_id', '=', 'gadgets.id')
                    ->where('gadget_configs.name', OperatorContentConversion::GADGET_HTML);
            })
            ->where('gadgets.context', 'home')
            ->where('gadgets.name', self::GADGET)
            ->orderByRaw('gadgets.sort_order IS NULL, gadgets.sort_order')
            ->orderBy('gadgets.id')
            ->get(['gadgets.id', 'gadgets.zone', 'gadget_configs.value'])
            ->all();
    }

    /**
     * Read from the source, since the walk drops every smartphone gadget, in the order OpenPNE 3 drew
     * them (a NULL `sort_order` first, as MySQL sorts it). Of a config name's rows the highest `id` is
     * read, where OpenPNE 3 took the last its unordered scan returned.
     *
     * @return list<array{id: int, name: string, markdown: string, converted: ConvertedOperatorHtml}>
     */
    private function smartphoneBoxes(string $sourcePrefix, ?string $sourceDatabase): array
    {
        $gadget = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'gadget');
        $config = InsertSelectCompiler::qualify($sourceDatabase, $sourcePrefix, 'gadget_config');
        $last = static fn (string $name): string => "(select c.`value` from {$config} c where c.`gadget_id` = g.`id` and c.`name` = '{$name}' order by c.`id` desc limit 1)";

        $rows = DB::select(
            'select g.`id`, g.`name`, '.$last('value').' as `value`, '.$last('title')." as `title` from {$gadget} g"
            .' where g.`type` = ? and g.`name` in (?, ?) order by g.`sort_order`, g.`id`',
            [self::SMARTPHONE_TYPE, ...self::SMARTPHONE_GADGETS],
        );

        $boxes = [];
        foreach ($rows as $row) {
            $converted = OperatorHtmlMarkdown::convert((string) $row->value);
            $markdown = self::blank($converted->markdown) ? '' : trim($converted->markdown);

            // OpenPNE 3 printed a truthy title escaped, as the box's h3.
            $title = $row->name === 'freeArea' ? $row->title : null;
            if ($markdown !== '' && $title !== null && $title !== '0' && ! self::blank($title)) {
                $markdown = trim(OperatorHtmlMarkdown::convert('<h3>'.htmlspecialchars($title, ENT_QUOTES | ENT_HTML5, 'UTF-8').'</h3>')->markdown)."\n\n".$markdown;
            }

            $boxes[] = ['id' => (int) $row->id, 'name' => (string) $row->name, 'markdown' => $markdown, 'converted' => $converted];
        }

        return $boxes;
    }

    /**
     * Every phone box with text once one of them draws text or an image for a member, else none: an
     * empty link or quote alone leaves the notice to the PC home's top.
     *
     * @param  list<array{id: int, name: string, markdown: string, converted: ConvertedOperatorHtml}>  $boxes
     * @return list<array{id: int, name: string, markdown: string, converted: ConvertedOperatorHtml}>
     */
    private static function chosen(array $boxes): array
    {
        $kept = self::kept($boxes);
        foreach ($kept as $box) {
            if (self::draws((string) MarkdownText::renderOperator($box['markdown']))) {
                return $kept;
            }
        }

        return [];
    }

    /**
     * Text, alt text included, or an image whose src names a host or a non-empty path: an empty,
     * `#…` or `?…` src resolves to the page itself. A src that names something yet fails to load is
     * not told apart.
     */
    private static function draws(string $html): bool
    {
        preg_match_all('/<img\b[^>]*\balt="([^"]*)"/', $html, $alts);
        if (! self::blank(html_entity_decode(strip_tags($html).implode('', $alts[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
            return true;
        }

        preg_match_all('/<img\b[^>]*\bsrc="([^"]*)"/', $html, $sources);
        foreach ($sources[1] as $src) {
            $url = parse_url(html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($url !== false && (($url['host'] ?? '') !== '' || ($url['path'] ?? '') !== '')) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{markdown: string}> $phone */
    private static function phoneNotice(array $phone): string
    {
        // OpenPNE 3 framed each phone box apart; without the rule a box's title reads as heading the boxes after it too.
        return implode("\n\n---\n\n", array_column($phone, 'markdown'));
    }

    /**
     * @param  list<array{id: int, name: string, markdown: string, converted: ConvertedOperatorHtml}>  $boxes
     * @return list<array{id: int, name: string, markdown: string, converted: ConvertedOperatorHtml}>
     */
    private static function kept(array $boxes): array
    {
        return array_values(array_filter($boxes, static fn (array $box): bool => $box['markdown'] !== ''));
    }

    /** Blank as a member sees it: a box of only U+3000, &nbsp; or zero-width characters would show an empty notice. */
    private static function blank(string $text): bool
    {
        return Str::trim($text) === '';
    }

    /** @param list<array{id: int, name: string}> $boxes */
    private static function names(array $boxes): string
    {
        return implode(', ', array_map(static fn (array $box): string => "#{$box['id']} {$box['name']}", $boxes));
    }

    /** @param array{id: int, name: string, converted: ConvertedOperatorHtml} $box */
    private static function losses(array $box): string
    {
        $parts = [];
        foreach (['removed' => $box['converted']->droppedElements, 'attributes dropped' => $box['converted']->droppedAttributes] as $label => $counts) {
            if ($counts !== []) {
                $parts[] = "{$label}: ".implode(', ', array_map(static fn (string $name, int $count): string => "{$name} x{$count}", array_keys($counts), $counts));
            }
        }

        return "#{$box['id']} {$box['name']} (".implode('; ', $parts).')';
    }
}
