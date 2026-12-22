<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Models\Member;
use App\Models\UpgradeState;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\RunReport;
use App\Upgrade\Runner\SourcePreflight;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\SourceNameRegistry;
use App\Upgrade\SourceSchema;
use App\Upgrade\Steps\DiaryImageUpgrade;
use App\Upgrade\Steps\DiaryUpgrade;
use App\Upgrade\Steps\FriendRequestUpgrade;
use App\Upgrade\Steps\FriendshipUpgrade;
use App\Upgrade\Steps\GroupMemberUpgrade;
use App\Upgrade\Steps\GroupUpgrade;
use App\Upgrade\Steps\MailTemplateUpgrade;
use App\Upgrade\Steps\MemberBlockUpgrade;
use App\Upgrade\Steps\MemberPreferenceUpgrade;
use App\Upgrade\Steps\MemberUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\SnsSettingUpgrade;
use App\Upgrade\UpgradeStep;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The source preflight's verdicts, driven through UpgradeRunner::run() on MySQL. */
class SourcePreflightTest extends TestCase
{
    use DatabaseMigrations;

    private const SOURCE_TABLES = ['diary', 'diary_image', 'community_member', 'community_member_position', 'member_relationship',
        'member_config', 'community', 'community_config', 'community_category', 'member', 'sns_config', 'plugin', 'gadget', 'navigation', 'notification_mail'];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('The preflight introspects information_schema and the runner executes on MySQL.');
        }

        $this->dropSourceTables();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->dropSourceTables();
        }

        parent::tearDown();
    }

    public function test_an_absent_plugin_is_warned_on_the_dry_run_too(): void
    {
        $this->createSource('member');
        $report = new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, dryRun: true);

        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, [new DiaryUpgrade]))->run(new RunOptions(dryRun: true), null, $report));

        $this->assertContains('WARN '.SourcePreflight::W_ABSENT_PLUGIN.': '.SourcePreflight::absentPluginMessage('diary'), $lines);
        $absent = array_values(array_filter($report->jsonSerialize()['warnings'], fn (array $w): bool => $w['code'] === 'W-ABSENT-PLUGIN'));
        $this->assertSame(['dropped'], array_column($absent, 'category'));
        $this->assertFalse($this->sourceExists('diary'), 'a dry run creates nothing');
    }

    public function test_absent_optional_plugin_group_is_created_empty_and_dropped(): void
    {
        // opDiary not installed (`diary` absent): the step no-ops against the empty ensure-existed
        // table, which is dropped afterwards.
        $this->createSource('member');
        [$ok, $output] = $this->runSteps([new DiaryUpgrade]);

        $this->assertTrue($ok);
        $this->assertStringContainsString('WARN '.SourcePreflight::W_ABSENT_PLUGIN.': '.SourcePreflight::absentPluginMessage('diary'), $output);
        $this->assertStringContainsString('DONE DiaryUpgrade: 0 rows', $output);
        $this->assertDatabaseCount('diaries', 0);
        $this->assertFalse($this->sourceExists('diary'), 'the ensure-existed table should be dropped');
    }

    public function test_missing_consumed_column_aborts_before_any_write(): void
    {
        $this->createSource('member_relationship');
        DB::statement('ALTER TABLE `member_relationship` DROP COLUMN `is_access_block`'); // MemberBlockUpgrade reads it

        [$ok, $output] = $this->runSteps([new FriendshipUpgrade, new FriendRequestUpgrade, new MemberBlockUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingColumnMessage('member_relationship', 'is_access_block'), $output);
        $this->assertDatabaseCount('friendships', 0);
        $this->assertDatabaseCount('member_blocks', 0);
        $this->assertDatabaseCount('openpne4_upgrade_state', 0);
    }

    public function test_missing_core_table_aborts(): void
    {
        // community_member_position is CORE (created by OpenPNE 3 migration 3.3.1), so its absence is a
        // broken/old source, not an uninstalled plugin.
        $this->createSource('community_member');

        [$ok, $output] = $this->runSteps([new GroupMemberUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingTableMessage('community_member_position'), $output);
        $this->assertDatabaseCount('group_members', 0);
        $this->assertDatabaseCount('openpne4_upgrade_state', 0);
    }

    public function test_a_run_reading_sns_config_requires_the_plugin_table_its_theme_pass_reads(): void
    {
        $this->createSource('sns_config');
        [$ok, $output] = $this->runSteps([new SnsSettingUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingTableMessage('plugin'), $output);

        $this->createSource('plugin');
        [$ok, $output] = $this->runSteps([new SnsSettingUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertStringContainsString('DONE classic_theme_selection', $output);
    }

    public function test_a_run_writing_sns_settings_without_reading_sns_config_leaves_the_theme_pass_out(): void
    {
        $this->createSource('plugin');
        $this->createSource('gadget');
        $this->createSource('navigation');

        [$ok, $output] = $this->runSteps([new PluginFeatureUpgrade], new RunOptions(dryRun: true));
        $this->assertTrue($ok, $output);
        $this->assertStringNotContainsString('classic_theme', $output);

        [$ok, $output] = $this->runSteps([new PluginFeatureUpgrade]);
        $this->assertTrue($ok, $output);
        $this->assertStringNotContainsString('classic_theme', $output);
    }

    public function test_partial_plugin_group_aborts(): void
    {
        // opDiary present (`diary`) but missing `diary_image` — an old/corrupt plugin.
        $this->createSource('diary');

        [$ok, $output] = $this->runSteps([new DiaryUpgrade, new DiaryImageUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::partialPluginMessage('opDiaryPlugin', '1.1.1', ['diary_image']), $output);
        $this->assertDatabaseCount('openpne4_upgrade_state', 0);
    }

    public function test_a_not_read_table_absence_does_not_partial_abort(): void
    {
        // Same `diary` present / `diary_image` absent, but the run reads only `diary` (no DiaryImageUpgrade),
        // so `diary_image` is outside the read set and must not trigger a partial abort.
        $this->createSource('diary');
        $this->createSource('member');

        [$ok] = $this->runSteps([new DiaryUpgrade]);

        $this->assertTrue($ok);
        $this->assertDatabaseCount('diaries', 0);
    }

    public function test_dry_run_aborts_on_errors_and_writes_nothing(): void
    {
        $this->createSource('community_member'); // community_member_position absent → error

        [$ok, $output] = $this->runSteps([new GroupMemberUpgrade], new RunOptions(dryRun: true));

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingTableMessage('community_member_position'), $output);
        $this->assertDatabaseCount('openpne4_upgrade_state', 0);
    }

    public function test_dry_run_reports_but_creates_nothing(): void
    {
        $this->createSource('member');
        [$ok, $output] = $this->runSteps([new DiaryUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok);
        $this->assertStringContainsString('would create empty source table `diary`', $output);
        $this->assertStringContainsString('PLAN DiaryUpgrade:', $output);
        $this->assertFalse($this->sourceExists('diary'), 'dry-run must not create the table');
        $this->assertDatabaseCount('openpne4_upgrade_state', 0);
    }

    public function test_force_restart_with_a_bad_source_keeps_existing_data(): void
    {
        // Existing target rows and a checkpoint that --force-restart would normally clear; target rows
        // only, since the run aborts on the preflight before any step reads a source member.
        [$a, $b] = Member::factory()->count(2)->create()->all();
        DB::table('friendships')->insert(['member_id' => $a->id, 'friend_id' => $b->id, 'created_at' => now()]);
        UpgradeState::create(['step_key' => 'FriendshipUpgrade', 'status' => UpgradeState::STATUS_COMPLETED]);

        $this->createSource('member_relationship');
        DB::statement('ALTER TABLE `member_relationship` DROP COLUMN `is_access_block`'); // preflight will reject

        [$ok] = $this->runSteps(
            [new FriendshipUpgrade, new FriendRequestUpgrade, new MemberBlockUpgrade],
            new RunOptions(forceRestart: true),
        );

        $this->assertFalse($ok);
        // reset() (which clears the targets and the checkpoints) must not run before the preflight abort.
        $this->assertDatabaseCount('friendships', 1);
        $this->assertDatabaseCount('openpne4_upgrade_state', 1);
    }

    public function test_unrecognised_config_names_that_differ_by_a_trailing_number_fold_into_one_family(): void
    {
        $this->createSource('member_config');
        $this->createSource('member');
        $this->seedMembers(1, 2);
        $this->insertConfig([
            ['member_id' => 1, 'name' => 'op_custom_badge_1', 'value' => '1'],
            ['member_id' => 2, 'name' => 'op_custom_badge_1', 'value' => '1'],
            ['member_id' => 1, 'name' => 'op_custom_badge_4', 'value' => '1'],
            ['member_id' => 1, 'name' => 'op_custom_badge_95', 'value' => '1'],
            ['member_id' => 1, 'name' => 'foo_bar', 'value' => 'x'],
            ['member_id' => 1, 'name' => 'foo_bar_7', 'value' => 'x'],
        ]);
        $report = new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, dryRun: true);

        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, [new MemberPreferenceUpgrade]))->run(new RunOptions(dryRun: true), null, $report));

        $family = SourcePreflight::unknownSourceFamilyMessage('member_config', 'op_custom_badge_*', ['op_custom_badge_1', 'op_custom_badge_4', 'op_custom_badge_95'], 4);
        $this->assertContains('WARN W-UNKNOWN-NAME: '.$family, $lines);
        $this->assertStringContainsString('(e.g. `op_custom_badge_1`, `op_custom_badge_4`, `op_custom_badge_95`)', $family);
        // A lone numbered name and its unnumbered sibling stay two lines: a family of one is a name.
        $this->assertContains('WARN W-UNKNOWN-NAME: '.SourcePreflight::unknownSourceNameMessage('member_config', 'foo_bar', 1), $lines);
        $this->assertContains('WARN W-UNKNOWN-NAME: '.SourcePreflight::unknownSourceNameMessage('member_config', 'foo_bar_7', 1), $lines);
        $this->assertCount(3, array_filter($lines, fn (string $l): bool => str_starts_with($l, 'WARN W-UNKNOWN-NAME')));
        $unknown = array_values(array_filter($report->jsonSerialize()['warnings'], fn (array $w): bool => $w['code'] === 'W-UNKNOWN-NAME'));
        $this->assertSame([4, 1, 1], array_column($unknown, 'count'));
        $this->assertSame('unknown', $unknown[0]['category']);
    }

    public function test_numbered_mail_names_are_not_folded(): void
    {
        $this->createSource('notification_mail');
        DB::table('notification_mail')->insert([
            ['name' => 'op_mail_1', 'renderer' => 'twig', 'is_enabled' => 1],
            ['name' => 'op_mail_2', 'renderer' => 'twig', 'is_enabled' => 1],
        ]);

        [$ok, $output] = $this->runSteps([new MailTemplateUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('notification_mail', 'op_mail_1', 1), $output);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('notification_mail', 'op_mail_2', 1), $output);
        $this->assertStringNotContainsString('matching', $output);
    }

    public function test_unrecognised_config_names_are_reported_with_row_counts(): void
    {
        $this->createSource('member_config');
        $this->createSource('member');
        $this->seedMembers(1, 2); // config rows for a member absent from the source are a broken dump
        $this->insertConfig([
            ['member_id' => 1, 'name' => 'op_custom_plugin_flag', 'value' => '1'],
            ['member_id' => 2, 'name' => 'op_custom_plugin_flag', 'value' => '0'],
            ['member_id' => 1, 'name' => 'op_another_custom', 'value' => 'x'],
            ['member_id' => 1, 'name' => 'diary_public_flag', 'value' => '1'],
            ['member_id' => 1, 'name' => 'is_send_pc_diaryReplyPost_mail', 'value' => '0'],
            ['member_id' => 1, 'name' => 'op_screen_name', 'value' => 'someone'],
            ['member_id' => 1, 'name' => 'notification_center', 'value' => 'a:0:{}'],
            ['member_id' => 1, 'name' => 'password_recovery_token', 'value' => 'tok'],
            ['member_id' => 1, 'name' => 'is_send_pc_friendLinkRequest_mail', 'value' => '1'],
        ]);

        [$ok, $output] = $this->runSteps([new MemberPreferenceUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok, 'an unrecognised name is a warning, not an abort');
        $this->assertStringContainsString(
            SourcePreflight::unknownSourceNameMessage('member_config', 'op_custom_plugin_flag', 2),
            $output,
        );
        $this->assertStringContainsString(
            SourcePreflight::unknownSourceNameMessage('member_config', 'op_another_custom', 1),
            $output,
        );
        // A migrated preference, a registry-derived notification key, and a deliberately-dropped
        // name are all recognised, so none of the three is reported.
        $this->assertStringNotContainsString('named `diary_public_flag`', $output);
        $this->assertStringNotContainsString('named `is_send_pc_diaryReplyPost_mail`', $output);
        $this->assertStringNotContainsString('named `op_screen_name`', $output);
        $this->assertStringNotContainsString('named `notification_center`', $output);
        $this->assertStringNotContainsString('named `password_recovery_token`', $output);
        $this->assertStringNotContainsString('named `is_send_pc_friendLinkRequest_mail`', $output);
    }

    public function test_registered_names_and_families_are_not_reported(): void
    {
        $registry = $this->app->make(SourceNameRegistry::class);
        $registry->recognise('member_config', 'op_vendor_token', 'Migrated by the vendor package.');
        $registry->recogniseFamily('member_config', 'op_vendor_flag_', 'Dropped by the vendor package.');

        $this->createSource('member_config');
        $this->createSource('member');
        $this->seedMembers(1);
        $this->insertConfig([
            ['member_id' => 1, 'name' => 'op_vendor_token', 'value' => 'x'],
            ['member_id' => 1, 'name' => 'op_vendor_flag_12', 'value' => '1'],
            ['member_id' => 1, 'name' => 'op_vendor_flagx_1', 'value' => '1'], // NOT the family
            ['member_id' => 1, 'name' => 'op_other_vendor', 'value' => '1'],
        ]);

        [$ok, $output] = $this->runSteps([new MemberPreferenceUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok);
        $this->assertStringNotContainsString('named `op_vendor_token`', $output);
        $this->assertStringNotContainsString('named `op_vendor_flag_12`', $output);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('member_config', 'op_vendor_flagx_1', 1), $output);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('member_config', 'op_other_vendor', 1), $output);
    }

    public function test_a_source_without_the_name_column_aborts_instead_of_failing_the_scan(): void
    {
        // The unknown-name scan reads `name`, the very column the structural check guards: a source
        // missing it must reach the abort, not blow up inside the scan.
        $this->createSource('member_config');
        DB::statement('ALTER TABLE `member_config` DROP COLUMN `name`');

        [$ok, $output] = $this->runSteps([new MemberPreferenceUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingColumnMessage('member_config', 'name'), $output);
        $this->assertStringNotContainsString('does not recognise', $output);
    }

    public function test_a_subquery_config_table_without_the_name_column_aborts(): void
    {
        // community_config is GroupUpgrade's subquery table, not its FROM table, so its columns
        // are outside the per-step consumed-column check — the scan must not be the thing that
        // discovers `name` is gone (GroupUpgrade's own subqueries read it too).
        foreach (['community', 'community_config', 'community_category', 'community_member_position'] as $table) {
            $this->createSource($table);
        }
        DB::statement('ALTER TABLE `community_config` DROP COLUMN `name`');

        [$ok, $output] = $this->runSteps([new GroupUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingColumnMessage('community_config', 'name'), $output);
        $this->assertStringNotContainsString('does not recognise', $output);
    }

    public function test_a_step_subset_reaching_member_config_only_by_subquery_still_requires_name(): void
    {
        // The runner is registry-injectable: with MemberUpgrade alone, no step has member_config as
        // its FROM table, so nothing else demands the column the scan reads.
        foreach (['member', 'member_config', 'sns_config'] as $table) {
            $this->createSource($table);
        }
        DB::statement('ALTER TABLE `member_config` DROP COLUMN `name`');

        [$ok, $output] = $this->runSteps([new MemberUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingColumnMessage('member_config', 'name'), $output);
    }

    public function test_the_community_message_opt_out_family_is_recognised_by_prefix(): void
    {
        $this->createSource('member_config');
        $this->createSource('member');
        $this->seedMembers(1);
        $this->insertConfig([
            ['member_id' => 1, 'name' => 'community_message_unsubscribe_5', 'value' => '1'],  // the opt-out family
            ['member_id' => 1, 'name' => 'community_message_unsubscribex_1', 'value' => '1'], // NOT the family
        ]);

        [$ok, $output] = $this->runSteps([new MemberPreferenceUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('member_config', 'community_message_unsubscribex_1', 1), $output);
        $this->assertStringNotContainsString('named `community_message_unsubscribe_5`', $output);
    }

    public function test_unrecognised_community_config_names_are_reported(): void
    {
        foreach (['community', 'community_config', 'community_category', 'community_member_position'] as $table) {
            $this->createSource($table); // GroupUpgrade reads all four
        }
        $this->createSource('member'); // community_member_position.member_id is preflight-checked against it
        DB::table('community_config')->insert([
            ['community_id' => 1, 'name' => 'op_custom_community_flag', 'value' => '1',
                'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00'],
            ['community_id' => 1, 'name' => 'register_policy', 'value' => 'open',
                'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00'],
            ['community_id' => 1, 'name' => 'community_admin_invited_12', 'value' => '1',   // the admin-invited family
                'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00'],
            ['community_id' => 1, 'name' => 'community_admin_invitedx_1', 'value' => '1',   // NOT the family
                'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00'],
        ]);

        [$ok, $output] = $this->runSteps([new GroupUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok);
        $this->assertStringContainsString(
            SourcePreflight::unknownSourceNameMessage('community_config', 'op_custom_community_flag', 1),
            $output,
        );
        $this->assertStringContainsString(
            SourcePreflight::unknownSourceNameMessage('community_config', 'community_admin_invitedx_1', 1),
            $output,
        );
        $this->assertStringNotContainsString('named `register_policy`', $output);
        $this->assertStringNotContainsString('named `community_admin_invited_12`', $output);
    }

    public function test_unrecognised_notification_mail_names_are_reported(): void
    {
        $this->createSource('notification_mail');
        DB::table('notification_mail')->insert([
            ['name' => 'pc_notifyNewMessage', 'renderer' => 'twig', 'is_enabled' => 1],   // migrated
            ['name' => 'pc_dailyNews', 'renderer' => 'twig', 'is_enabled' => 1],          // deliberately dropped
            ['name' => 'mobile_login', 'renderer' => 'twig', 'is_enabled' => 1],          // the mobile family
            ['name' => 'mobilex_foo', 'renderer' => 'twig', 'is_enabled' => 1],           // NOT the mobile family
            ['name' => 'op_thirdparty_mail', 'renderer' => 'twig', 'is_enabled' => 1],
        ]);

        [$ok, $output] = $this->runSteps([new MailTemplateUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok);
        $this->assertStringContainsString(
            SourcePreflight::unknownSourceNameMessage('notification_mail', 'op_thirdparty_mail', 1),
            $output,
        );
        // `mobile_` is a prefix, not a LIKE pattern: its `_` must not swallow the x.
        $this->assertStringContainsString(
            SourcePreflight::unknownSourceNameMessage('notification_mail', 'mobilex_foo', 1),
            $output,
        );
        $this->assertStringNotContainsString('named `pc_notifyNewMessage`', $output);
        $this->assertStringNotContainsString('named `pc_dailyNews`', $output);
        $this->assertStringNotContainsString('named `mobile_login`', $output);
    }

    public function test_unrecognised_sns_config_names_are_reported(): void
    {
        $this->createSource('sns_config');
        $this->createSource('plugin');
        $this->app->make(SourceNameRegistry::class)->recognise('sns_config', 'op_vendor_option', 'Migrated by the vendor package.');
        $names = [
            'sns_name', 'is_use_captcha', 'Theme_used', 'enable_language',   // copied, read by a pass, dropped
            'richtextarea_default_mode', 'mobile_frontend_core_color_3',      // the prefix families
            'OpenPNE_revision', 'opVendorPlugin_revision', 'opVendorPlugin_needs_data_load', // the bookkeeping
            'op_auth_OpenID_plugin_enable_pc', 'op_auth_OpenID_plugin_invite_mode', // the OpenID admin form
            'op_vendor_option',                                               // registered by a package
            'google_AJAX_search_api_key',                                     // left by an OpenPNE 3 before 3.8.27
            'site_policy_revision', 'site_foo_needs_data_load', 'opFooPluginXrevision', 'richtextareax_mode', 'site_banner_text',
        ];
        DB::table('sns_config')->insert(array_map(static fn (string $name): array => ['name' => $name, 'value' => '1'], $names));

        [$ok, $output] = $this->runSteps([new SnsSettingUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('sns_config', 'site_banner_text', 1), $output);
        // The bookkeeping suffix names a plugin, and neither family is a LIKE pattern.
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('sns_config', 'site_policy_revision', 1), $output);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('sns_config', 'site_foo_needs_data_load', 1), $output);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('sns_config', 'opFooPluginXrevision', 1), $output);
        $this->assertStringContainsString(SourcePreflight::unknownSourceNameMessage('sns_config', 'richtextareax_mode', 1), $output);
        $this->assertSame(5, substr_count($output, 'W-UNKNOWN-NAME'), $output);
    }

    public function test_a_source_holding_only_recognised_names_reports_nothing(): void
    {
        $this->createSource('member_config');
        $this->createSource('member');
        $this->seedMembers(1, 2); // config rows for a member absent from the source are a broken dump
        $this->insertConfig([['member_id' => 1, 'name' => 'age_public_flag', 'value' => '2']]);

        [$ok, $output] = $this->runSteps([new MemberPreferenceUpgrade], new RunOptions(dryRun: true));

        $this->assertTrue($ok);
        $this->assertStringNotContainsString('does not recognise', $output);
    }

    private function seedMembers(int ...$ids): void
    {
        foreach ($ids as $id) {
            DB::table('member')->insert(['id' => $id, 'name' => "Member {$id}", 'is_login_rejected' => 0,
                'is_active' => 1, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00']);
        }
    }

    /** @param list<array{member_id: int, name: string, value: string}> $rows */
    private function insertConfig(array $rows): void
    {
        DB::table('member_config')->insert(array_map(static fn (array $row): array => $row + [
            'name_value_hash' => md5($row['name'].$row['value']),
            'created_at' => '2020-01-01 00:00:00',
            'updated_at' => '2020-01-01 00:00:00',
        ], $rows));
    }

    /**
     * @param  list<UpgradeStep>  $steps
     * @return array{0: bool, 1: string}
     */
    private function runSteps(array $steps, ?RunOptions $options = null): array
    {
        $lines = [];
        $ok = (new UpgradeRunner(new InsertSelectCompiler, $steps))->run(
            $options ?? new RunOptions,
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        return [$ok, implode("\n", $lines)];
    }

    private function createSource(string $table): void
    {
        DB::statement(SourceSchema::default()->createStatement($table, withoutForeignKeys: true));
    }

    private function sourceExists(string $table): bool
    {
        return DB::selectOne(
            'select 1 from information_schema.tables where table_schema = ? and table_name = ? limit 1',
            [DB::connection()->getDatabaseName(), $table],
        ) !== null;
    }

    private function dropSourceTables(): void
    {
        foreach (self::SOURCE_TABLES as $table) {
            DB::statement("DROP TABLE IF EXISTS `{$table}`");
        }
    }
}
