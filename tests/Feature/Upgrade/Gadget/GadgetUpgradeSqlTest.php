<?php

namespace Tests\Feature\Upgrade\Gadget;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Steps\GadgetConfigUpgrade;
use App\Upgrade\Steps\GadgetUpgrade;
use App\Upgrade\Verify\UpgradeVerifier;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * The gadget INSERT...SELECT, exercising the type→(context, zone) split, the PC-context keep
 * filter, and the config-row scoping.
 */
class GadgetUpgradeSqlTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['gadget', 'gadget_config', 'navigation', 'plugin'];
    }

    public function test_splits_the_type_into_context_and_zone_keeping_the_original(): void
    {
        $this->seedGadget(1, 'top', 'informationBox');
        $this->seedGadget(2, 'profileSideMenu', 'friendListBox');
        $this->seedGadget(3, 'loginContents', 'loginForm');
        $this->seedGadget(4, 'sideBannerContents', 'languageSelecterBox');

        $this->runUpgrade();

        $this->assertDatabaseHas('gadgets', ['id' => 1, 'context' => 'home', 'zone' => 'top', 'source_type' => 'top']);
        $this->assertDatabaseHas('gadgets', ['id' => 2, 'context' => 'profile', 'zone' => 'sideMenu', 'source_type' => 'profileSideMenu']);
        $this->assertDatabaseHas('gadgets', ['id' => 3, 'context' => 'login', 'zone' => 'contents', 'source_type' => 'loginContents']);
        $this->assertDatabaseHas('gadgets', ['id' => 4, 'context' => 'sidebanner', 'zone' => 'contents', 'source_type' => 'sideBannerContents']);
    }

    public function test_drops_mobile_and_smartphone_and_dailynews_types(): void
    {
        $this->seedGadget(1, 'top', 'informationBox');
        $this->seedGadget(2, 'mobileTop', 'informationBox');
        $this->seedGadget(3, 'smartphoneContents', 'informationBox');

        $this->runUpgrade();

        $this->assertDatabaseHas('gadgets', ['id' => 1]);
        $this->assertDatabaseMissing('gadgets', ['id' => 2]);
        $this->assertDatabaseMissing('gadgets', ['id' => 3]);
    }

    public function test_preserves_sparse_ids(): void
    {
        $this->seedGadget(7, 'contents', 'searchBox');
        $this->seedGadget(42, 'top', 'informationBox');

        $this->runUpgrade();

        $this->assertDatabaseHas('gadgets', ['id' => 7]);
        $this->assertDatabaseHas('gadgets', ['id' => 42]);
    }

    public function test_migrates_config_only_for_kept_gadgets(): void
    {
        $this->seedGadget(1, 'contents', 'freeArea');     // kept (home)
        $this->seedGadget(2, 'mobileContents', 'freeArea'); // dropped
        $this->seedConfig(10, 1, 'title', 'Hello');
        $this->seedConfig(20, 2, 'title', 'Mobile');

        $this->runUpgrade();

        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => 1, 'name' => 'title', 'value' => 'Hello']);
        $this->assertDatabaseMissing('gadget_configs', ['gadget_id' => 2]);
    }

    public function test_a_source_config_named_like_the_markdown_row_is_not_copied(): void
    {
        $this->seedGadget(1, 'contents', 'freeArea');
        $this->seedConfig(10, 1, 'value', '<b>HTML</b>');
        $this->seedConfig(11, 1, 'value_markdown', 'from OpenPNE 3');

        $this->runUpgrade();

        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => 1, 'name' => 'value', 'value' => '<b>HTML</b>']);
        $this->assertDatabaseMissing('gadget_configs', ['gadget_id' => 1, 'name' => 'value_markdown']);
    }

    public function test_verify_does_not_count_the_markdown_rows_the_run_adds(): void
    {
        $this->seedGadget(1, 'contents', 'freeArea');
        $this->seedConfig(10, 1, 'value', '<b>HTML</b>');
        $steps = [new GadgetUpgrade, new GadgetConfigUpgrade];

        (new UpgradeRunner(new InsertSelectCompiler, $steps))->run(new RunOptions);

        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => 1, 'name' => 'value_markdown', 'value' => '**HTML**']);
        $lines = [];
        (new UpgradeVerifier(new InsertSelectCompiler, $steps))->verify(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $this->assertStringContainsString('PASS GadgetConfigUpgrade', implode("\n", $lines));
    }

    public function test_renames_builtin_names_by_exact_match_only(): void
    {
        $this->seedGadget(1, 'top', 'communityJoinListBox');
        // A lookalike and an unknown plugin gadget keep their own names (and stay Unsupported):
        // the map is an exact-match CASE, never a substring rewrite.
        $this->seedGadget(2, 'top', 'communityJoinListBoxWide');
        $this->seedGadget(3, 'top', 'somePluginBox');
        $this->seedGadget(4, 'contents', 'recentCommunityTopicComment');
        $this->seedGadget(5, 'contents', 'recentCommunityTopicCommentSns');
        $this->seedGadget(6, 'contents', 'recentCommunityEventComment');
        $this->seedGadget(7, 'contents', 'recentCommunityEventCommentSns');

        $this->runUpgrade();

        $names = DB::table('gadgets')->whereIn('id', [1, 2, 3, 4, 5, 6, 7])->pluck('name', 'id');
        $this->assertSame('groupJoinListBox', $names[1]);
        $this->assertSame('communityJoinListBoxWide', $names[2]);
        $this->assertSame('somePluginBox', $names[3]);
        $this->assertSame('recentGroupTopicComment', $names[4]);
        $this->assertSame('recentGroupTopicCommentSns', $names[5]);
        $this->assertSame('recentGroupEventComment', $names[6]);
        $this->assertSame('recentGroupEventCommentSns', $names[7]);
    }

    public function test_a_disabled_timeline_plugins_boxes_stay_behind_only_where_the_timeline_stays_on(): void
    {
        foreach ([
            'plugin off, activity box placed' => [0, true, false],
            'plugin off, no activity box' => [0, false, true],
            'plugin on, activity box placed' => [1, true, true],
        ] as $case => [$isEnabled, $box, $copied]) {
            foreach (['gadget', 'gadget_config', 'plugin'] as $table) {
                DB::table($table)->delete();
            }
            DB::table('gadget_configs')->delete();
            DB::table('gadgets')->delete();
            DB::table('plugin')->insert(['name' => 'opTimelinePlugin', 'is_enabled' => $isEnabled, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
            $this->seedGadget(1, 'contents', 'timelineAll');
            $this->seedGadget(2, 'contents', 'freeArea');
            $this->seedGadget(3, 'profileContents', 'timelineProfile');
            $this->seedConfig(10, 1, 'limit', '5');
            if ($box) {
                $this->seedGadget(4, 'contents', 'activityBox');
            }

            $this->runUpgrade();

            $this->assertSame(array_values(array_filter([$copied ? 1 : null, 2, $copied ? 3 : null, $box ? 4 : null])), DB::table('gadgets')->orderBy('id')->pluck('id')->all(), $case);
            $this->assertSame($copied, DB::table('gadget_configs')->where('gadget_id', 1)->exists(), $case);
        }
    }

    private function runUpgrade(): void
    {
        $compiler = new InsertSelectCompiler;
        DB::statement($compiler->compile(new GadgetUpgrade));
        DB::statement($compiler->compile(new GadgetConfigUpgrade));
    }

    private function seedGadget(int $id, string $type, string $name, ?int $sort = 0): void
    {
        DB::table('gadget')->insert([
            'id' => $id,
            'type' => $type,
            'name' => $name,
            'sort_order' => $sort,
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }

    private function seedConfig(int $id, int $gadgetId, string $name, string $value): void
    {
        DB::table('gadget_config')->insert([
            'id' => $id,
            'gadget_id' => $gadgetId,
            'name' => $name,
            'value' => $value,
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }
}
