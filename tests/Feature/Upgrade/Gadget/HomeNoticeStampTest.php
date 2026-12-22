<?php

declare(strict_types=1);

namespace Tests\Feature\Upgrade\Gadget;

use App\Services\SnsSettingService;
use App\Support\MarkdownText;
use App\Support\SnsSettingKey;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\HomeNoticeStamp;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\RunReport;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\SourceSchema;
use App\Upgrade\Steps\GadgetConfigUpgrade;
use App\Upgrade\Steps\GadgetUpgrade;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class HomeNoticeStampTest extends UpgradeSqlTestCase
{
    private const TARGETS = ['gadgets', 'gadget_configs'];

    /** What the gadget steps read, each also under the `op_` prefix. */
    private const SOURCES = ['gadget', 'gadget_config', 'navigation', 'plugin'];

    protected function sourceTables(): array
    {
        return [...self::SOURCES, ...array_map(static fn (string $table): string => "op_{$table}", self::SOURCES)];
    }

    protected function createSourceTables(): void
    {
        foreach (self::SOURCES as $table) {
            $ddl = SourceSchema::default()->createStatement($table, withoutForeignKeys: true);
            DB::statement($ddl);
            DB::statement(str_replace("`{$table}`", "`op_{$table}`", $ddl));
        }
    }

    public function test_the_top_boxes_are_copied_in_the_order_classic_draws_them(): void
    {
        $this->box(1, 'top', null, '<p>Third</p>');
        $this->box(2, 'top', 5, '<p><strong>Second</strong></p>');
        $this->box(3, 'top', 1, '<p>First <a href="/diary">link</a></p>');

        app(SnsSettingService::class)->get(SnsSettingKey::HomeNotice);
        $lines = $this->stamp();

        $this->assertSame("First [link](/diary)\n\n**Second**\n\nThird", $this->notice());
        $this->assertSame($this->notice(), app(SnsSettingService::class)->get(SnsSettingKey::HomeNotice));
        $this->assertStringContainsString('copied to the Modern home notice', implode("\n", $lines));
        $this->assertStringNotContainsString('WARN', implode("\n", $lines));
    }

    public function test_a_notice_past_the_short_setting_limit_is_copied_whole(): void
    {
        $this->box(1, 'top', 0, '<p>'.str_repeat('あ', 100).'</p>');

        $this->stamp();

        $this->assertSame(str_repeat('あ', 100), $this->notice());
    }

    #[DataProvider('blankRows')]
    public function test_a_blank_row_is_written_and_a_written_one_stands(string $blank): void
    {
        $this->box(1, 'top', 0, '<p>From OpenPNE 3</p>');

        DB::table('sns_settings')->insert(['key' => 'home_notice', 'value' => $blank]);
        $this->stamp();
        $this->assertSame('From OpenPNE 3', $this->notice());

        DB::table('sns_settings')->where('key', 'home_notice')->update(['value' => 'Written here']);
        $lines = $this->stamp();
        $this->assertSame('Written here', $this->notice());
        $this->assertStringNotContainsString('copied to the Modern home notice', implode("\n", $lines));
    }

    /** @return array<string, array{string}> */
    public static function blankRows(): array
    {
        return ['empty' => [''], 'whitespace' => ["  \n"]];
    }

    /** The settings cache is warmed on the default layout first, so a stamp reading it stale would copy. */
    #[DataProvider('layoutsWithoutTheTop')]
    public function test_a_layout_without_the_top_copies_nothing_and_names_the_box(string $layout, string $hiddenSide): void
    {
        app(SnsSettingService::class)->get(SnsSettingKey::GadgetHomeLayout);
        DB::table('sns_settings')->insert(['key' => SnsSettingKey::GadgetHomeLayout->value, 'value' => $layout]);
        $this->box(7, 'top', 0, '<p>Hidden</p>');
        $this->box(8, 'sideMenu', 0, '<p>Side</p>');

        $lines = implode("\n", $this->stamp());

        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_NOT_COPIED.': 2 information box(es)', $lines);
        $this->assertStringContainsString('#7 top, which the home layout does not show; #8 sideMenu'.$hiddenSide.'.', $lines);
    }

    public function test_a_hidden_top_box_stays_uncopied_when_the_smartphone_home_is_copied(): void
    {
        app(SnsSettingService::class)->get(SnsSettingKey::GadgetHomeLayout);
        DB::table('sns_settings')->insert(['key' => SnsSettingKey::GadgetHomeLayout->value, 'value' => 'layoutC']);
        $this->box(7, 'top', 0, '<p>Hidden</p>');
        $this->phoneBox(10, 'freeArea', 0, '<p>Phone</p>');

        $lines = implode("\n", $this->stamp());

        $this->assertSame('Phone', $this->notice());
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_NOT_COPIED.': 1 information box(es) on the home not copied to the Modern home notice: #7 top, which the home layout does not show.', $lines);
        $this->assertStringNotContainsString(HomeNoticeStamp::W_FROM_SMARTPHONE, $lines);
    }

    /** @return array<string, array{string, string}> */
    public static function layoutsWithoutTheTop(): array
    {
        return [
            'B' => ['layoutB', ''],
            'C' => ['layoutC', ', which the home layout does not show'],
        ];
    }

    public function test_a_stored_layout_a_copies_the_top(): void
    {
        DB::table('sns_settings')->insert(['key' => SnsSettingKey::GadgetHomeLayout->value, 'value' => 'layoutA']);
        $this->box(1, 'top', 0, '<p>Top</p>');

        $this->stamp();

        $this->assertSame('Top', $this->notice());
    }

    public function test_the_other_home_zones_are_reported_and_the_side_banner_and_empty_boxes_are_not(): void
    {
        $this->box(1, 'top', 0, '<p>Top</p>');
        $this->box(2, 'contents', 0, '<p>Center</p>');
        $this->box(3, 'sideMenu', 0, '<p>Side</p>');
        $this->box(4, 'bottom', 0, '<script>x()</script>');
        $this->box(5, 'sideBannerContents', 0, '<p>Banner</p>');

        $lines = implode("\n", $this->stamp());

        $this->assertSame('Top', $this->notice());
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_NOT_COPIED.': 2 information box(es)', $lines);
        $this->assertStringContainsString('#2 contents; #3 sideMenu.', $lines);
    }

    public function test_boxes_that_convert_to_nothing_write_nothing(): void
    {
        $this->box(1, 'top', 0, '<script>x()</script>');
        $this->box(2, 'top', 1, '   ');

        $lines = implode("\n", $this->stamp());

        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
        $this->assertStringNotContainsString('WARN', $lines);
    }

    public function test_a_notice_over_the_limit_is_reported_and_not_written(): void
    {
        $this->box(1, 'top', 0, '<p>'.str_repeat('a', 40000).'</p>');
        $this->box(2, 'top', 1, '<p>'.str_repeat('b', 40000).'</p>');

        $lines = implode("\n", $this->stamp());

        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_TOO_LARGE.':', $lines);
    }

    public function test_a_written_notice_stands_without_a_size_warning(): void
    {
        $this->box(1, 'top', 0, '<p>'.str_repeat('a', 40000).'</p>');
        $this->box(2, 'top', 1, '<p>'.str_repeat('b', 40000).'</p>');
        DB::table('sns_settings')->insert(['key' => 'home_notice', 'value' => 'Written here']);

        $lines = implode("\n", $this->stamp());

        $this->assertSame('Written here', $this->notice());
        $this->assertStringNotContainsString('WARN', $lines);
    }

    public function test_the_smartphone_home_boxes_win_in_the_order_openpne_3_drew_them(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->box(2, 'top', 1, '<p>PC too</p>');
        $this->phoneBox(10, 'freeArea', 2, '<p>Third</p>', 'Hello <World>');
        $this->phoneBox(11, 'informationBox', 1, '<p>Second</p>');
        $this->phoneBox(12, 'freeArea', null, '<p>First</p>');
        $this->phoneBox(13, 'freeArea', 0, '   ', 'Only a title');
        $this->phoneBox(14, 'freeArea', 0, '<p>Login</p>', null, 'smartphoneLoginContents');
        $this->phoneBox(15, 'languageSelecterBox', 0, '<p>Other kind</p>');

        $lines = implode("\n", $this->stamp());

        $this->assertSame("First\n\n---\n\nSecond\n\n---\n\n### Hello &lt;World&gt;\n\nThird", $this->notice());
        $this->assertSame(3, substr_count((string) MarkdownText::renderOperator($this->notice()), '<p>'));
        $this->assertSame(2, substr_count((string) MarkdownText::renderOperator($this->notice()), '<hr'));
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_FROM_SMARTPHONE.': The Modern home notice was copied from the smartphone home (#12 freeArea, #11 informationBox, #10 freeArea), not from the 2 information box(es) at the top of the home (#1, #2)', $lines);
        $this->assertStringContainsString('The smartphone home\'s boxes were copied to the Modern home notice, which is edited', $lines);
        $this->assertStringNotContainsString(HomeNoticeStamp::W_NOT_COPIED, $lines);
        $this->assertStringNotContainsString(HomeNoticeStamp::W_MARKUP_DROPPED, $lines);
    }

    public function test_a_title_heads_its_box_as_openpne_3_judged_it_and_the_last_config_row_wins(): void
    {
        $this->phoneBox(10, 'freeArea', 0, '<p>Zero</p>', '0');
        $this->phoneBox(11, 'freeArea', 1, '<p>Blank</p>', "\u{3000}");
        $this->phoneBox(12, 'freeArea', 2, '<p>Old</p>', 'Old title');
        $this->seedConfig(12, 'value', '<p>New</p>', 2012);
        $this->seedConfig(12, 'title', 'New title', 3012);
        $this->phoneBox(13, 'informationBox', 3, '<p>Info</p>', 'Not drawn');

        $this->stamp();

        $this->assertSame("Zero\n\n---\n\nBlank\n\n---\n\n### New title\n\nNew\n\n---\n\nInfo", $this->notice());
    }

    public function test_a_prefixed_source_in_another_database_is_read(): void
    {
        $db = $this->makeSourceDatabase();
        try {
            $this->phoneBox(10, 'freeArea', 0, '<p>Unprefixed</p>');
            $this->seedGadget(20, 'smartphoneContents', 'freeArea', 0, 'op_');
            $this->seedConfig(20, 'value', '<p>This database</p>', null, 'op_');
            $this->seedGadget(30, 'smartphoneContents', 'freeArea', 0, "{$db}.op_");
            $this->seedConfig(30, 'value', '<p>The source database</p>', null, "{$db}.op_");

            $this->stamp(prefix: 'op_', database: $db);

            $this->assertSame('The source database', $this->notice());
        } finally {
            DB::statement('DROP DATABASE IF EXISTS `'.$db.'`');
        }
    }

    public function test_a_smartphone_home_that_converts_to_nothing_leaves_the_top_to_be_copied(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->phoneBox(10, 'freeArea', 0, '<script>x()</script>', 'A title');
        $this->phoneBox(11, 'informationBox', 1, " \n ");

        $lines = implode("\n", $this->stamp());

        $this->assertSame('PC', $this->notice());
        $this->assertStringContainsString('The home\'s top information boxes were copied to the Modern home notice; from now on the two are separate', $lines);
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_MARKUP_DROPPED.': 1 smartphone home box(es) hold markup the Modern home notice cannot carry: #10 freeArea (removed: script x1).', $lines);
        $this->assertStringNotContainsString(HomeNoticeStamp::W_FROM_SMARTPHONE, $lines);
    }

    public function test_smartphone_boxes_of_only_wide_or_non_breaking_spaces_leave_the_top_to_be_copied(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->box(2, 'top', 1, '&nbsp;');
        $this->phoneBox(10, 'freeArea', 0, "\u{3000}");
        $this->phoneBox(11, 'freeArea', 1, '&nbsp;', 'A title');
        $this->phoneBox(12, 'informationBox', 2, "&nbsp;\u{3000}");

        $planned = [];
        (new HomeNoticeStamp)->plan('', null, new RunReport(function (string $line) use (&$planned): void {
            $planned[] = $line;
        }));
        $lines = implode("\n", $this->stamp());

        $this->assertStringContainsString('PLAN would copy the home\'s top information boxes into home_notice', implode("\n", $planned));
        $this->assertSame('PC', $this->notice());
        $this->assertStringNotContainsString(HomeNoticeStamp::W_FROM_SMARTPHONE, $lines);
        $this->assertStringNotContainsString(HomeNoticeStamp::W_NOT_COPIED, $lines);
    }

    public function test_a_wide_space_indent_is_kept_in_a_smartphone_box(): void
    {
        $this->phoneBox(10, 'freeArea', 0, "\u{3000}Hello");

        $this->stamp();

        $this->assertSame("\u{3000}Hello", $this->notice());
    }

    public function test_an_information_box_alone_on_the_smartphone_home_wins_over_the_top(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->phoneBox(10, 'informationBox', 0, '<p>Phone info</p>');
        $this->phoneBox(11, 'freeArea', 1, '', 'A title');

        $planned = [];
        (new HomeNoticeStamp)->plan('', null, new RunReport(function (string $line) use (&$planned): void {
            $planned[] = $line;
        }));
        $lines = implode("\n", $this->stamp());

        $this->assertStringContainsString('PLAN would copy the smartphone home\'s boxes (#10 informationBox) into home_notice', implode("\n", $planned));
        $this->assertSame('Phone info', $this->notice());
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_FROM_SMARTPHONE.': The Modern home notice was copied from the smartphone home (#10 informationBox), not from the 1 information box(es) at the top of the home (#1)', $lines);
        $this->assertStringContainsString('The smartphone home\'s boxes were copied to the Modern home notice, which is edited', $lines);
        $this->assertStringNotContainsString(HomeNoticeStamp::W_NOT_COPIED, $lines);
    }

    /** Each converts to Markdown that is not blank yet draws neither text nor an image. */
    public function test_smartphone_boxes_that_draw_nothing_leave_the_top_to_be_copied(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->phoneBox(10, 'informationBox', 0, '<a href="/help">&nbsp;</a>');
        $this->phoneBox(11, 'freeArea', 1, '<blockquote>&nbsp;</blockquote>');
        $this->phoneBox(12, 'informationBox', 2, '<a href="/help">&#8203;</a>');
        $this->phoneBox(13, 'informationBox', 3, '<img src="data:image/png;base64,AAAA" alt="">');
        $this->phoneBox(14, 'informationBox', 4, '<img src="#" alt=""><img src="?size=1" alt=" ">');
        $this->phoneBox(15, 'informationBox', 5, '<img src="data:image/png;base64,AAAA" alt="&nbsp;">');

        $planned = [];
        (new HomeNoticeStamp)->plan('', null, new RunReport(function (string $line) use (&$planned): void {
            $planned[] = $line;
        }));
        $lines = implode("\n", $this->stamp());

        $this->assertStringContainsString('PLAN would copy the home\'s top information boxes into home_notice', implode("\n", $planned));
        $this->assertSame('PC', $this->notice());
        $this->assertStringNotContainsString(HomeNoticeStamp::W_FROM_SMARTPHONE, $lines);
    }

    public function test_an_image_alone_on_the_smartphone_home_wins_and_a_box_drawing_nothing_rides_along(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->phoneBox(10, 'informationBox', 0, '<img src="#" alt=""><img src="/images/notice.png" alt="">');
        $this->phoneBox(11, 'informationBox', 1, '<a href="/help">&nbsp;</a>');

        $this->stamp();

        $this->assertStringStartsWith('![](#)![](/images/notice.png)', $this->notice());
        $this->assertStringEndsWith("---\n\n[](/help)", $this->notice());
    }

    public function test_the_alt_text_of_an_image_left_without_a_source_counts_as_text(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->phoneBox(10, 'informationBox', 0, '<img src="data:image/png;base64,AAAA" alt="Notice">');

        $this->stamp();

        $this->assertSame('![Notice]()', $this->notice());
    }

    public function test_a_smartphone_script_with_nothing_to_copy_is_still_named(): void
    {
        $this->phoneBox(10, 'freeArea', 0, '<script>x()</script>');
        $this->phoneBox(11, 'freeArea', 1, '  ');

        $lines = implode("\n", $this->stamp());

        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_MARKUP_DROPPED.': 1 smartphone home box(es) hold markup the Modern home notice cannot carry: #10 freeArea (removed: script x1).', $lines);
    }

    public function test_markup_the_notice_cannot_hold_is_named_for_each_smartphone_box(): void
    {
        $this->phoneBox(10, 'freeArea', 0, '<p style="color:red">Hi</p><script>x()</script>');
        $this->phoneBox(11, 'freeArea', 1, '<p>Plain</p>');
        $this->phoneBox(12, 'informationBox', 2, '<iframe src="https://example.com/"></iframe><p>There</p>');

        $lines = implode("\n", $this->stamp());

        $this->assertSame("Hi\n\n---\n\nPlain\n\n---\n\nThere", $this->notice());
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_MARKUP_DROPPED.': 2 smartphone home box(es) hold markup the Modern home notice cannot carry: #10 freeArea (removed: script x1; attributes dropped: style x1); #12 informationBox (removed: iframe x1).', $lines);
        $this->assertStringNotContainsString(HomeNoticeStamp::W_FROM_SMARTPHONE, $lines);
    }

    public function test_a_written_notice_stands_and_the_smartphone_warnings_stay_quiet(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->phoneBox(10, 'freeArea', 0, '<p style="color:red">Phone</p>');
        DB::table('sns_settings')->insert(['key' => 'home_notice', 'value' => 'Written here']);

        $lines = implode("\n", $this->stamp());

        $this->assertSame('Written here', $this->notice());
        $this->assertStringNotContainsString('WARN', $lines);
    }

    public function test_smartphone_boxes_over_the_limit_are_reported_and_the_top_is_not_copied_instead(): void
    {
        $this->box(1, 'top', 0, '<p>PC</p>');
        $this->phoneBox(10, 'informationBox', 0, '<p>'.str_repeat('a', 40000).'</p>');
        $this->phoneBox(11, 'informationBox', 1, '<p>'.str_repeat('b', 40000).'</p>');

        $lines = implode("\n", $this->stamp());

        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
        $this->assertStringContainsString('WARN '.HomeNoticeStamp::W_TOO_LARGE.': The smartphone home\'s boxes (#10 informationBox, #11 informationBox) come to', $lines);
        $this->assertStringNotContainsString(HomeNoticeStamp::W_FROM_SMARTPHONE, $lines);

        $planned = [];
        (new HomeNoticeStamp)->plan('', null, new RunReport(function (string $line) use (&$planned): void {
            $planned[] = $line;
        }));
        $this->assertStringContainsString('PLAN would copy nothing into home_notice: the smartphone home\'s boxes (#10 informationBox, #11 informationBox) come to', implode("\n", $planned));
    }

    public function test_a_run_without_the_gadget_steps_leaves_the_notice_alone(): void
    {
        $this->box(1, 'top', 0, '<p>Top</p>');

        $this->stamp(['gadgets']);

        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
    }

    public function test_the_runner_copies_after_the_walk_and_only_plans_on_a_dry_run(): void
    {
        $this->seedGadget(1, 'top', 'informationBox', 0);
        $this->seedConfig(1, 'value', '<p>Welcome</p>');

        $lines = [];
        $this->assertTrue($this->runner()->run(new RunOptions(dryRun: true), function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $this->assertStringContainsString('PLAN would copy the home\'s top information boxes into home_notice', implode("\n", $lines));
        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);

        $this->assertTrue($this->runner()->run(new RunOptions));
        $this->assertSame('Welcome', app(SnsSettingService::class)->get(SnsSettingKey::HomeNotice));
    }

    public function test_the_runner_reads_the_smartphone_home_from_the_prefixed_source(): void
    {
        $this->phoneBox(11, 'freeArea', 0, '<p>Unprefixed</p>');
        $this->seedGadget(1, 'top', 'informationBox', 0, 'op_');
        $this->seedConfig(1, 'value', '<p>Welcome</p>', null, 'op_');
        $this->seedGadget(10, 'smartphoneContents', 'freeArea', 0, 'op_');
        $this->seedConfig(10, 'value', '<p>Welcome, phone</p>', null, 'op_');

        $lines = [];
        $this->assertTrue($this->runner()->run(new RunOptions(dryRun: true, sourcePrefix: 'op_'), function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $this->assertStringContainsString('PLAN would copy the smartphone home\'s boxes (#10 freeArea) into home_notice if it is blank (the Modern home shows it on top), not the home\'s top information boxes.', implode("\n", $lines));

        $this->assertTrue($this->runner()->run(new RunOptions(sourcePrefix: 'op_')));

        $this->assertSame('Welcome, phone', app(SnsSettingService::class)->get(SnsSettingKey::HomeNotice));
        $this->assertSame(1, DB::table('gadgets')->count());
    }

    public function test_the_runner_reads_the_smartphone_home_from_another_database(): void
    {
        $db = $this->makeSourceDatabase();
        try {
            $this->seedGadget(10, 'smartphoneContents', 'freeArea', 0, 'op_');
            $this->seedConfig(10, 'value', '<p>This database</p>', null, 'op_');
            $this->seedGadget(20, 'smartphoneContents', 'freeArea', 0, "{$db}.op_");
            $this->seedConfig(20, 'value', '<p>The source database</p>', null, "{$db}.op_");

            $lines = [];
            $this->assertTrue($this->runner()->run(new RunOptions(dryRun: true, sourcePrefix: 'op_', sourceDatabase: $db), function (string $line) use (&$lines): void {
                $lines[] = $line;
            }));
            $this->assertStringContainsString('PLAN would copy the smartphone home\'s boxes (#20 freeArea)', implode("\n", $lines));

            $this->assertTrue($this->runner()->run(new RunOptions(sourcePrefix: 'op_', sourceDatabase: $db)));

            $this->assertSame('The source database', app(SnsSettingService::class)->get(SnsSettingKey::HomeNotice));
        } finally {
            DB::statement('DROP DATABASE IF EXISTS `'.$db.'`');
        }
    }

    public function test_a_run_that_fails_after_the_gadgets_copies_nothing(): void
    {
        $this->seedGadget(1, 'top', 'informationBox', 0);
        $this->seedConfig(1, 'value', '<p>Welcome</p>');

        $runner = new UpgradeRunner(new InsertSelectCompiler, [new GadgetUpgrade, new GadgetConfigUpgrade, new BrokenGadgetUpgrade]);

        $this->assertFalse($runner->run(new RunOptions, function (): void {}));
        $this->assertSame(1, DB::table('gadgets')->count());
        $this->assertDatabaseMissing('sns_settings', ['key' => 'home_notice']);
    }

    /**
     * @param  list<string>  $targets
     * @return list<string>
     */
    private function stamp(array $targets = self::TARGETS, string $prefix = '', ?string $database = null): array
    {
        if (DB::table('gadgets')->doesntExist()) {
            $compiler = new InsertSelectCompiler;
            DB::statement($compiler->compile(new GadgetUpgrade));
            DB::statement($compiler->compile(new GadgetConfigUpgrade));
        }

        $lines = [];
        (new HomeNoticeStamp)->run($targets, $prefix, $database, new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        return $lines;
    }

    private function notice(): ?string
    {
        return DB::table('sns_settings')->where('key', 'home_notice')->value('value');
    }

    private function box(int $id, string $type, ?int $sort, string $html): void
    {
        $this->seedGadget($id, $type, 'informationBox', $sort);
        $this->seedConfig($id, 'value', $html);
    }

    private function phoneBox(int $id, string $name, ?int $sort, string $html, ?string $title = null, string $type = 'smartphoneContents'): void
    {
        $this->seedGadget($id, $type, $name, $sort);
        $this->seedConfig($id, 'value', $html);
        if ($title !== null) {
            $this->seedConfig($id, 'title', $title, $id + 1000);
        }
    }

    /** @return string a fresh database holding the SOURCES empty under the `op_` prefix, for the test to drop */
    private function makeSourceDatabase(): string
    {
        $db = 'op3_home_notice_src_'.bin2hex(random_bytes(6));
        DB::statement('CREATE DATABASE `'.$db.'`');
        foreach (self::SOURCES as $table) {
            DB::statement(str_replace("`{$table}`", "`{$db}`.`op_{$table}`", SourceSchema::default()->createStatement($table, withoutForeignKeys: true)));
        }

        return $db;
    }

    private function runner(): UpgradeRunner
    {
        return new UpgradeRunner(new InsertSelectCompiler, [new GadgetUpgrade, new GadgetConfigUpgrade]);
    }

    private function seedGadget(int $id, string $type, string $name, ?int $sort, string $prefix = ''): void
    {
        DB::table("{$prefix}gadget")->insert([
            'id' => $id,
            'type' => $type,
            'name' => $name,
            'sort_order' => $sort,
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }

    private function seedConfig(int $gadgetId, string $name, string $value, ?int $id = null, string $prefix = ''): void
    {
        DB::table("{$prefix}gadget_config")->insert([
            'id' => $id ?? $gadgetId,
            'gadget_id' => $gadgetId,
            'name' => $name,
            'value' => $value,
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }
}

final class BrokenGadgetUpgrade extends GadgetUpgrade
{
    public function targetTable(): string
    {
        return 'no_such_table';
    }
}
