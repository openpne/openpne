<?php

namespace Tests\Feature\Upgrade\Feature;

use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\TimelinePluginPreflight;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\SourceSchema;
use App\Upgrade\Steps\GadgetUpgrade;
use App\Upgrade\Steps\GroupEventPluginFeatureUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\TimelinePostUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * The `plugin` → `sns_settings` copy: a row is written only for a plugin OpenPNE 3 had switched
 * off, so absent / enabled both stay absent here too.
 */
class PluginFeatureUpgradeSqlTest extends UpgradeSqlTestCase
{
    /** Each also under the `op_` prefix. */
    private const SOURCES = ['plugin', 'gadget', 'navigation', 'activity_data', 'activity_image', 'member', 'community'];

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

    public function test_an_absent_plugin_row_writes_nothing(): void
    {
        // OpenPNE 3 wrote `plugin` rows lazily: no row is an enabled plugin, and enabled units
        // have no row in OpenPNE 4 either.
        $before = DB::table('sns_settings')->count();

        $this->runUpgrade();

        $this->assertSame($before, DB::table('sns_settings')->count());
    }

    public function test_an_enabled_plugin_writes_nothing(): void
    {
        $this->seedPlugin('opDiaryPlugin', isEnabled: 1);
        $before = DB::table('sns_settings')->count();

        $this->runUpgrade();

        $this->assertSame($before, DB::table('sns_settings')->count());
    }

    public function test_a_disabled_plugin_writes_a_zero_row(): void
    {
        $this->seedPlugin('opDiaryPlugin', isEnabled: 0);
        $this->seedPlugin('opMessagePlugin', isEnabled: 1);

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_diary_enabled', 'value' => '0']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'feature_direct_message_enabled']);
    }

    public function test_the_topic_plugin_takes_events_down_too(): void
    {
        // OpenPNE 3 shipped the topic board and events in one plugin; OpenPNE 4 toggles them
        // separately, so the one disabled row becomes two rows through two steps.
        $this->seedPlugin('opCommunityTopicPlugin', isEnabled: 0);

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_group_topic_enabled', 'value' => '0']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_group_event_enabled', 'value' => '0']);
        // The container itself was not switchable in OpenPNE 3, so it keeps no row (= enabled).
        $this->assertDatabaseMissing('sns_settings', ['key' => 'feature_group_enabled']);
    }

    public function test_a_disabled_like_plugin_switches_reactions_off(): void
    {
        $this->seedPlugin('opLikePlugin', isEnabled: 0);

        $this->runUpgrade();
        app(SnsSettingService::class)->clearCache();

        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_reactions_enabled', 'value' => '0']);
        $this->assertFalse(Feature::Reactions->enabled());
    }

    public function test_an_enabled_like_plugin_leaves_reactions_on(): void
    {
        $this->seedPlugin('opLikePlugin', isEnabled: 1);

        $this->runUpgrade();
        app(SnsSettingService::class)->clearCache();

        $this->assertDatabaseMissing('sns_settings', ['key' => 'feature_reactions_enabled']);
        $this->assertTrue(Feature::Reactions->enabled());
    }

    public function test_unknown_plugin_names_are_ignored(): void
    {
        $this->seedPlugin('opSomeThirdPartyPlugin', isEnabled: 0);
        $before = DB::table('sns_settings')->count();

        $this->runUpgrade();

        $this->assertSame($before, DB::table('sns_settings')->count());
    }

    public function test_the_written_rows_switch_the_units_off_at_runtime(): void
    {
        $this->seedPlugin('opCommunityTopicPlugin', isEnabled: 0);

        $this->runUpgrade();
        app(SnsSettingService::class)->clearCache();

        $this->assertFalse(Feature::GroupTopic->enabled());
        $this->assertFalse(Feature::GroupEvent->enabled());
        $this->assertTrue(Feature::Group->enabled());
        $this->assertTrue(Feature::Diary->enabled());
    }

    public function test_a_disabled_timeline_plugin_switches_the_timeline_off_where_no_activity_was_placed(): void
    {
        $this->seedPlugin('opTimelinePlugin', isEnabled: 0);
        $this->seedGadget('contents', 'timelineAll');
        $this->seedNavigation('@member_search');
        $this->seedPost();

        $this->runUpgrade();
        app(SnsSettingService::class)->clearCache();

        $this->assertFalse(Feature::Timeline->enabled());
        $this->assertSame([['W-TIMELINE-OFF-WITH-POSTS', 1]], $this->warnings());
    }

    public function test_a_disabled_timeline_plugin_leaves_the_timeline_on_where_core_activity_was_placed(): void
    {
        foreach ([
            'home box' => fn () => $this->seedGadget('contents', 'activityBox'),
            'everyone box' => fn () => $this->seedGadget('top', 'allMemberActivityBox'),
            'profile box' => fn () => $this->seedGadget('profileContents', 'activityBox'),
            'feature-phone box' => fn () => $this->seedGadget('mobileTop', 'activityBox'),
            'friend link' => fn () => $this->seedNavigation('friend/showActivity'),
            'everyone link' => fn () => $this->seedNavigation('/member/showAllMemberActivity'),
        ] as $case => $place) {
            foreach (['plugin', 'gadget', 'navigation'] as $table) {
                DB::table($table)->delete();
            }
            DB::table('sns_settings')->where('key', 'feature_timeline_enabled')->delete();
            $this->seedPlugin('opTimelinePlugin', isEnabled: 0);
            $this->seedPlugin('opDiaryPlugin', isEnabled: 0);
            $place();

            $this->runUpgrade();

            $this->assertDatabaseMissing('sns_settings', ['key' => 'feature_timeline_enabled']);
            $this->assertDatabaseHas('sns_settings', ['key' => 'feature_diary_enabled', 'value' => '0']);
            $this->assertSame([], $this->warnings(), $case);
            DB::table('sns_settings')->where('key', 'feature_diary_enabled')->delete();
        }
    }

    public function test_the_plugins_leftover_boxes_are_reported_where_the_timeline_stays_on(): void
    {
        $this->seedGadget('contents', 'activityBox');
        $this->seedGadget('contents', 'timelineAll');
        $this->seedGadget('smartphoneContents', 'timelineAll'); // GadgetUpgrade copies no smartphone gadget anyway
        $this->seedPlugin('opTimelinePlugin', isEnabled: 1);
        $this->assertSame([], $this->warnings());

        DB::table('plugin')->update(['is_enabled' => 0]);
        $this->assertSame([['W-TIMELINE-PLUGIN-GADGET', 1]], $this->warnings());
    }

    public function test_the_dry_run_reports_a_timeline_that_comes_up_off_from_the_prefixed_source(): void
    {
        $this->seedPlugin('opTimelinePlugin', isEnabled: 0);
        $this->seedGadget('contents', 'activityBox');
        $this->seedPost();
        $this->seedPost();
        DB::table('member')->insert(['id' => 1, 'name' => 'Author', 'is_active' => 1, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
        foreach (['plugin', 'activity_data', 'member'] as $table) {
            DB::statement("INSERT INTO `op_{$table}` SELECT * FROM `{$table}`");
        }
        $steps = [new PluginFeatureUpgrade, new GadgetUpgrade, new TimelinePostUpgrade];

        $lines = [];
        (new UpgradeRunner(new InsertSelectCompiler, $steps))->run(new RunOptions(dryRun: true, sourcePrefix: 'op_'), function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertContains('WARN W-TIMELINE-OFF-WITH-POSTS: '.TimelinePluginPreflight::offMessage(2), $lines, implode("\n", $lines));
    }

    /** @return list<array{0: string, 1: int|null}> */
    private function warnings(): array
    {
        return array_map(fn ($w): array => [$w->code, $w->count], (new TimelinePluginPreflight)->inspect('', null)->warnings);
    }

    private function seedGadget(string $type, string $name): void
    {
        DB::table('gadget')->insert(['type' => $type, 'name' => $name, 'sort_order' => 10, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
    }

    private function seedNavigation(string $uri): void
    {
        DB::table('navigation')->insert(['type' => 'secure_global', 'uri' => $uri, 'sort_order' => 10, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
    }

    private function seedPost(): void
    {
        DB::table('activity_data')->insert(['member_id' => 1, 'body' => 'hello', 'public_flag' => 1, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
    }

    private function runUpgrade(): void
    {
        $compiler = new InsertSelectCompiler;

        DB::statement($compiler->compile(new PluginFeatureUpgrade));
        DB::statement($compiler->compile(new GroupEventPluginFeatureUpgrade));
    }

    private function seedPlugin(string $name, int $isEnabled): void
    {
        DB::table('plugin')->insert([
            'name' => $name,
            'is_enabled' => $isEnabled,
            'created_at' => '2018-01-02 03:04:05',
            'updated_at' => '2018-01-02 03:04:05',
        ]);
    }
}
