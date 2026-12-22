<?php

namespace Tests\Feature\Upgrade\Verify;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Steps\FriendFeatureUpgrade;
use App\Upgrade\Steps\GroupEventPluginFeatureUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\SnsSettingUpgrade;
use App\Upgrade\Steps\UploadFileFeatureUpgrade;
use App\Upgrade\UpgradeStep;
use App\Upgrade\Verify\UpgradeVerifier;
use App\Upgrade\Verify\VerifyReport;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * Check A over `sns_settings`, the one target several steps write: each step's count must see only
 * the rows it owns (UpgradeStep::targetFilter). The table also collects rows no step wrote — the
 * runner's post-walk surface_mode stamp, and the enabled-by-default rows the admin Features page
 * materializes on its first save — and none of them may read as target drift.
 */
class VerifierSharedTargetTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['plugin', 'sns_config', 'gadget', 'navigation'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedSource();
        $this->runUpgrade();
    }

    private function runUpgrade(): void
    {
        (new UpgradeRunner(new InsertSelectCompiler, $this->settingSteps()))->run(new RunOptions);
    }

    public function test_a_clean_migration_passes_on_a_mixed_settings_table(): void
    {
        // The upgrade wrote two disabled units, the runner stamped surface_mode, and an operator then
        // saved the Features page — materializing a '1' row for every unit still enabled.
        $this->materializeEnabledFeatureRows();

        [$report, $out] = $this->verify();

        $this->assertFalse($report->failed(), $out);
        $this->assertStringContainsString('PASS SnsSettingUpgrade', $out);
        $this->assertStringContainsString('PASS PluginFeatureUpgrade', $out);
        $this->assertStringContainsString('PASS GroupEventPluginFeatureUpgrade', $out);
        $this->assertStringContainsString('PASS FriendFeatureUpgrade', $out);
        $this->assertStringContainsString('PASS UploadFileFeatureUpgrade', $out);
        $this->assertDatabaseHas('sns_settings', ['key' => 'surface_mode', 'value' => 'classic_default']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'feature_upload_file_enabled', 'value' => '1']);
    }

    public function test_a_force_restart_rerun_stays_clean(): void
    {
        // Reset clears the shared target once (the steps' target tables are deduped), so re-inserting
        // the same keys cannot collide on the primary key and the post-walk stamp lands again.
        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, $this->settingSteps()))->run(new RunOptions(forceRestart: true)));

        [$report, $out] = $this->verify();

        $this->assertFalse($report->failed(), $out);
        $this->assertDatabaseHas('sns_settings', ['key' => 'surface_mode', 'value' => 'classic_default']);
    }

    public function test_a_stamped_form_default_is_not_target_drift(): void
    {
        // A source that never saved the SNS settings page: the stamp adds the sns_name row the copy did not.
        DB::table('sns_settings')->truncate();
        DB::table('openpne4_upgrade_state')->truncate();
        DB::table('sns_config')->where('name', 'sns_name')->delete();
        $this->runUpgrade();

        [$report, $out] = $this->verify();

        $this->assertFalse($report->failed(), $out);
        $this->assertDatabaseHas('sns_settings', ['key' => 'sns_name', 'value' => 'MySNS']);
    }

    public function test_a_null_source_row_landing_on_the_form_default_is_not_target_drift(): void
    {
        DB::table('sns_settings')->truncate();
        DB::table('openpne4_upgrade_state')->truncate();
        DB::table('sns_config')->where('name', 'sns_name')->update(['value' => null]);
        $this->runUpgrade();

        [$report, $out] = $this->verify();

        $this->assertFalse($report->failed(), $out);
        $this->assertDatabaseHas('sns_settings', ['key' => 'sns_name', 'value' => 'MySNS']);
    }

    public function test_a_posting_row_left_out_for_the_timeline_plugin_is_not_target_drift(): void
    {
        // -1 stands for no plugin row.
        foreach ([1 => null, 0 => '0', -1 => '0'] as $isEnabled => $posting) {
            DB::table('sns_settings')->truncate();
            DB::table('openpne4_upgrade_state')->truncate();
            DB::table('plugin')->where('name', 'opTimelinePlugin')->delete();
            if ($isEnabled >= 0) {
                DB::table('plugin')->insert(['name' => 'opTimelinePlugin', 'is_enabled' => $isEnabled, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
            }
            DB::table('sns_config')->updateOrInsert(['name' => 'is_allow_post_activity'], ['value' => '0']);
            $this->runUpgrade();

            [$report, $out] = $this->verify();

            $this->assertFalse($report->failed(), $out);
            $this->assertSame($posting, DB::table('sns_settings')->where('key', 'timeline_posting_enabled')->value('value'), (string) $isEnabled);
        }
    }

    public function test_a_lost_stamped_row_is_still_caught(): void
    {
        DB::table('sns_settings')->truncate();
        DB::table('openpne4_upgrade_state')->truncate();
        DB::table('sns_config')->where('name', 'sns_name')->delete();
        // Copied rather than stamped, so sns_name is the only stamp.
        DB::table('sns_config')->insert(['name' => 'enable_cmd', 'value' => '1']);
        $this->runUpgrade();
        DB::table('sns_settings')->where('key', 'sns_name')->delete();

        [$report, $out] = $this->verify();

        $this->assertTrue($report->failed());
        $this->assertStringContainsString('FAIL SnsSettingUpgrade: target mismatch', $out);
        $this->assertStringContainsString('stamped=1', $out);
    }

    public function test_a_site_without_the_box_saving_the_features_page_is_not_target_drift(): void
    {
        DB::table('sns_settings')->truncate();
        DB::table('openpne4_upgrade_state')->truncate();
        DB::table('gadget')->delete();
        $this->runUpgrade();
        DB::table('sns_settings')->insert(['key' => 'feature_upload_file_enabled', 'value' => '0']);

        [$report, $out] = $this->verify();

        $this->assertFalse($report->failed(), $out);
        $this->assertStringContainsString('PASS UploadFileFeatureUpgrade', $out);
    }

    public function test_scoping_still_catches_a_lost_row(): void
    {
        DB::table('sns_settings')->where('key', 'feature_diary_enabled')->delete();

        [$report, $out] = $this->verify();

        $this->assertTrue($report->failed());
        $this->assertStringContainsString('FAIL PluginFeatureUpgrade', $out);
        $this->assertStringContainsString('PASS SnsSettingUpgrade', $out);
    }

    /** @return array{0: VerifyReport, 1: string} */
    private function verify(): array
    {
        $lines = [];
        $report = (new UpgradeVerifier(new InsertSelectCompiler, $this->settingSteps()))
            ->verify(new RunOptions, function (string $line) use (&$lines): void {
                $lines[] = $line;
            });

        return [$report, implode("\n", $lines)];
    }

    /** @return list<UpgradeStep> */
    private function settingSteps(): array
    {
        return [new SnsSettingUpgrade, new PluginFeatureUpgrade, new GroupEventPluginFeatureUpgrade, new FriendFeatureUpgrade, new UploadFileFeatureUpgrade];
    }

    private function seedSource(): void
    {
        DB::table('sns_config')->insert([
            ['name' => 'sns_name', 'value' => 'My SNS'],
            ['name' => 'enable_friend_link', 'value' => '0'],
            ['name' => 'is_use_captcha', 'value' => '0'], // not migrated (security key)
        ]);

        foreach ([['opDiaryPlugin', 0], ['opCommunityTopicPlugin', 0], ['opMessagePlugin', 1]] as [$name, $isEnabled]) {
            DB::table('plugin')->insert([
                'name' => $name,
                'is_enabled' => $isEnabled,
                'created_at' => '2018-01-02 03:04:05',
                'updated_at' => '2018-01-02 03:04:05',
            ]);
        }

        // Two fMenu rows still switch the one key on once.
        foreach ([7, 9] as $id) {
            DB::table('gadget')->insert(['id' => $id, 'type' => 'sideBannerContents', 'name' => 'fMenu', 'sort_order' => $id, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
        }
    }

    /** What the admin Features page does on its first save: store every key of the group, enabled ones too. */
    private function materializeEnabledFeatureRows(): void
    {
        foreach (['feature_direct_message_enabled', 'feature_timeline_enabled', 'feature_group_enabled'] as $key) {
            DB::table('sns_settings')->insert(['key' => $key, 'value' => '1']);
        }
    }
}
