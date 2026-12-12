<?php

namespace Tests\Feature\Upgrade\Feature;

use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\GroupEventPluginFeatureUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * The `plugin` → `sns_settings` copy: a row is written only for a plugin OpenPNE 3 had switched
 * off, so absent / enabled both stay absent here too.
 */
class PluginFeatureUpgradeSqlTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['plugin'];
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
