<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Support\SnsSettingKey;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\RunReport;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\SourceSchema;
use App\Upgrade\Steps\FriendFeatureUpgrade;
use App\Upgrade\Steps\SnsSettingUpgrade;
use App\Upgrade\UpgradeStep;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The notice reads a source table only the structural verdict guarantees, so the cases that matter are
 * the runs that must not read it at all: a subset without an sns_config step, and a source missing
 * the table, which has to abort the way it always did.
 */
class UncopiedSettingsNoticeRunnerTest extends TestCase
{
    use DatabaseMigrations;

    private const PREFIX = 'op3_';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('The notice reads a qualified source table and the runner executes on MySQL.');
        }

        $this->dropSourceTables();
        $this->createSourceTable('');
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->dropSourceTables();
        }

        parent::tearDown();
    }

    public function test_the_openpne3_size_is_reported_with_the_env_value_to_set(): void
    {
        $this->seedSize('300K');

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade]);

        $this->assertTrue($ok);
        $this->assertStringContainsString(
            'WARN W-SETTING-IN-ENV: sns_config image_max_filesize = 300K is not copied; to keep it, set OPENPNE_IMAGE_MAX_UPLOAD_KB=300 in .env (per file, kilobytes).',
            $output,
        );
    }

    public function test_a_size_that_cannot_be_read_is_reported_as_such(): void
    {
        $this->seedSize('abc');

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade]);

        $this->assertTrue($ok, 'an unreadable value is a warning, not an abort');
        $this->assertStringContainsString('image_max_filesize = abc is not copied and could not be read as a size; set OPENPNE_IMAGE_MAX_UPLOAD_KB yourself', $output);
    }

    public function test_no_row_reports_nothing(): void
    {
        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade]);

        $this->assertTrue($ok);
        $this->assertStringNotContainsString('image_max_filesize', $output);
    }

    public function test_a_null_size_reports_nothing(): void
    {
        $this->seedSize(null);

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade]);

        $this->assertTrue($ok);
        $this->assertStringNotContainsString('image_max_filesize', $output);
    }

    public function test_a_real_run_reports_it_too(): void
    {
        $this->seedSize('2M');

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade], dryRun: false);

        $this->assertTrue($ok);
        $this->assertStringContainsString('OPENPNE_IMAGE_MAX_UPLOAD_KB=2048', $output);
    }

    public function test_a_null_value_of_a_migrated_setting_is_reported_with_the_default_that_applies(): void
    {
        DB::table('sns_config')->insert(['name' => 'is_allow_web_public_flag_age', 'value' => null]);

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade], dryRun: false);

        $this->assertTrue($ok);
        $this->assertStringContainsString(
            "WARN W-SETTING-NULL: sns_config `is_allow_web_public_flag_age` is NULL and is not copied: OpenPNE 3 read its default there, and `allow_web_public_age` keeps its default here ('0').",
            $output,
        );
        $this->assertDatabaseMissing('sns_settings', ['key' => 'allow_web_public_age']);
    }

    public function test_a_null_value_of_a_setting_with_an_openpne3_form_default_is_reported_with_that_default(): void
    {
        DB::table('sns_config')->insert(['name' => 'sns_name', 'value' => null]);

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade], dryRun: false);

        $this->assertTrue($ok);
        $this->assertStringContainsString(
            "WARN W-SETTING-NULL: sns_config `sns_name` is NULL and is not copied: OpenPNE 3 read its default there, and `sns_name` lands on that default here ('MySNS') unless a row is already set.",
            $output,
        );
        $this->assertDatabaseHas('sns_settings', ['key' => 'sns_name', 'value' => 'MySNS']);
    }

    public function test_a_hand_edited_spelling_the_source_collation_still_matches_is_reported(): void
    {
        // Case, a trailing space and a full-width letter are all one name under utf8mb3_unicode_ci.
        DB::table('sns_config')->insert(['name' => 'Ｉs_Allow_Web_Public_Flag_Age ', 'value' => null]);

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade], dryRun: false);

        $this->assertTrue($ok);
        $this->assertStringContainsString('sns_config `Ｉs_Allow_Web_Public_Flag_Age ` is NULL and is not copied', $output);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'allow_web_public_age']);
    }

    public function test_every_migrated_setting_with_a_null_value_is_copied_or_reported(): void
    {
        // The notice's name list and the step's filter are built apart from the same disposition; a key
        // one has and the other lacks would be dropped in silence.
        $keys = array_filter(SnsSettingKey::cases(), static fn (SnsSettingKey $key): bool => $key->isMigratedFromOp3());
        foreach ($keys as $key) {
            DB::table('sns_config')->insert(['name' => $key->op3SourceName(), 'value' => null]);
        }

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade], dryRun: false);

        $this->assertTrue($ok);
        foreach ($keys as $key) {
            $notice = "sns_config `{$key->op3SourceName()}` is NULL";
            if ($key->op3NullValueIsKept()) {
                $this->assertDatabaseHas('sns_settings', ['key' => $key->value, 'value' => '']);
                $this->assertStringNotContainsString($notice, $output, "{$key->op3SourceName()} is copied as empty, not reported");
            } elseif ($key->op3FormDefault() !== null) {
                $this->assertDatabaseHas('sns_settings', ['key' => $key->value, 'value' => $key->op3FormDefault()]);
                $this->assertStringContainsString($notice, $output, "{$key->op3SourceName()} lands on the OpenPNE 3 default and is reported");
            } else {
                $this->assertDatabaseMissing('sns_settings', ['key' => $key->value]);
                $this->assertStringContainsString($notice, $output, "{$key->op3SourceName()} is left out and must be reported");
            }
        }
    }

    /** @return array<string, array{?int, string, ?string, string}> */
    public static function reportedPostingRows(): array
    {
        return [
            'an enabled row' => [1, 'W-SETTING-IGNORED-BY-PLUGIN', null, "sns_config `is_allow_post_activity` = '0' is not copied: the `plugin` table shows opTimelinePlugin enabled, and its own screens and API did not read the setting (only its feature-phone screens did). `timeline_posting_enabled` keeps its default here ('1'). If the plugin had been removed from OpenPNE 3's disk, members could not post there: change it in the admin settings."],
            'no row' => [null, 'W-SETTING-PLUGIN-UNRECORDED', '0', "sns_config `is_allow_post_activity` = '0' is copied, but the source has no `plugin` row for opTimelinePlugin, so whether it was enabled is not known. Its own screens and API did not read the setting: if it was installed and enabled, members could post there, and `timeline_posting_enabled` should be set to '1' in the admin settings."],
        ];
    }

    #[DataProvider('reportedPostingRows')]
    public function test_an_off_posting_switch_the_timeline_plugin_may_have_ignored_is_reported(?int $pluginEnabled, string $code, ?string $copied, string $message): void
    {
        DB::table('sns_config')->insert(['name' => 'is_allow_post_activity', 'value' => '0']);
        if ($pluginEnabled !== null) {
            $this->seedTimelinePlugin('opTimelinePlugin', $pluginEnabled);
        }
        $report = new RunReport(dryRun: false);

        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, [new SnsSettingUpgrade]))->run(new RunOptions, null, $report));

        $warnings = $report->jsonSerialize()['warnings'];
        $this->assertCount(1, $warnings);
        $this->assertSame([$code, 'review', null], [$warnings[0]['code'], $warnings[0]['category'], $warnings[0]['count']]);
        $this->assertSame($message, $warnings[0]['message']);
        $this->assertSame($copied, DB::table('sns_settings')->where('key', 'timeline_posting_enabled')->value('value'));
    }

    /** @return array<string, array{?int, string, string}> */
    public static function emptyPostingRows(): array
    {
        return [
            'an enabled row' => [1, "WARN W-SETTING-IGNORED-BY-PLUGIN: sns_config `IS_ALLOW_POST_ACTIVITY` = '' is not copied: the `plugin` table shows opTimelinePlugin enabled", 'W-SETTING-PLUGIN-UNRECORDED'],
            'no row' => [null, "WARN W-SETTING-PLUGIN-UNRECORDED: sns_config `IS_ALLOW_POST_ACTIVITY` = '' is copied", 'W-SETTING-IGNORED-BY-PLUGIN'],
        ];
    }

    /** Both names in other letter cases: the filter and this query must compare them the same way. */
    #[DataProvider('emptyPostingRows')]
    public function test_an_empty_posting_switch_reads_as_off_and_is_reported_in_a_dry_run(?int $pluginEnabled, string $reported, string $other): void
    {
        DB::table('sns_config')->insert(['name' => 'IS_ALLOW_POST_ACTIVITY', 'value' => '']);
        if ($pluginEnabled !== null) {
            $this->seedTimelinePlugin('OPTIMELINEPLUGIN', $pluginEnabled);
        }

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade]);

        $this->assertTrue($ok);
        $this->assertStringContainsString($reported, $output);
        $this->assertStringNotContainsString($other, $output);
    }

    /** @return array<string, array{?string, ?int, string}> */
    public static function unreportedPostingRows(): array
    {
        return [
            'on with no row, which is copied' => ['1', null, 'opTimelinePlugin'],
            'on with the plugin enabled, which the default already is' => ['1', 1, 'opTimelinePlugin'],
            'NULL, which the NULL notice reports' => [null, null, 'opTimelinePlugin'],
            'NULL with the plugin enabled' => [null, 1, 'opTimelinePlugin'],
            'off with the plugin switched off, which is copied' => ['0', 0, 'opTimelinePlugin'],
            'off with the plugin switched off in other letters' => ['0', 0, 'OPTIMELINEPLUGIN'],
        ];
    }

    #[DataProvider('unreportedPostingRows')]
    public function test_a_posting_switch_that_applies_as_openpne3_applied_it_is_not_reported(?string $value, ?int $pluginEnabled, string $plugin): void
    {
        DB::table('sns_config')->insert(['name' => 'is_allow_post_activity', 'value' => $value]);
        if ($pluginEnabled !== null) {
            $this->seedTimelinePlugin($plugin, $pluginEnabled);
        }

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade], dryRun: false);

        $this->assertTrue($ok);
        $this->assertStringNotContainsString('W-SETTING-IGNORED-BY-PLUGIN', $output);
        $this->assertStringNotContainsString('W-SETTING-PLUGIN-UNRECORDED', $output);
        if ($value === null) {
            $this->assertStringContainsString('WARN W-SETTING-NULL: sns_config `is_allow_post_activity` is NULL', $output);
        }
    }

    public function test_the_posting_switch_follows_a_prefixed_plugin_table_in_a_real_run(): void
    {
        $this->dropSourceTables();
        $this->createSourceTable('');
        $this->createSourceTable(self::PREFIX);
        // The unprefixed plugin table says enabled; the run reads the prefixed one, which has no row.
        $this->seedTimelinePlugin('opTimelinePlugin', 1);
        DB::table(self::PREFIX.'sns_config')->insert(['name' => 'is_allow_post_activity', 'value' => '0']);

        [$ok, $output] = $this->upgrade(
            [new SnsSettingUpgrade],
            new RunOptions(sourcePrefix: self::PREFIX, sourceDatabase: DB::getDatabaseName()),
        );

        $this->assertTrue($ok, $output);
        $this->assertStringContainsString('WARN W-SETTING-PLUGIN-UNRECORDED', $output);
        $this->assertStringNotContainsString('W-SETTING-IGNORED-BY-PLUGIN', $output);
        $this->assertDatabaseHas('sns_settings', ['key' => 'timeline_posting_enabled', 'value' => '0']);
    }

    public function test_a_null_value_of_a_setting_never_copied_is_not_reported(): void
    {
        DB::table('sns_config')->insert(['name' => 'enable_pc', 'value' => null]);

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade], dryRun: false);

        $this->assertTrue($ok);
        $this->assertStringNotContainsString('enable_pc', $output);
    }

    public function test_the_command_prints_a_value_that_looks_like_a_console_tag(): void
    {
        // An unknown colour in an unescaped `<fg=…>` makes the console formatter throw.
        $this->seedSize('<fg=bogus>300K');
        $this->app->instance(UpgradeRunner::class, new UpgradeRunner(new InsertSelectCompiler, [new SnsSettingUpgrade]));

        $this->artisan('openpne:upgrade-from-3', ['--dry-run' => true])
            ->expectsOutputToContain('image_max_filesize = <fg=bogus>300K is not copied')
            ->assertSuccessful();
    }

    public function test_the_env_value_is_also_a_machine_readable_hint(): void
    {
        $this->seedSize('1M');
        $report = new RunReport(function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, dryRun: true);

        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, [new SnsSettingUpgrade]))->run(new RunOptions(dryRun: true), null, $report));

        $this->assertContains('ENV_HINT OPENPNE_IMAGE_MAX_UPLOAD_KB=1024', $lines);
        $this->assertSame(['OPENPNE_IMAGE_MAX_UPLOAD_KB' => '1024'], (array) $report->jsonSerialize()['env_hints']);
        $this->assertSame(['W-SETTING-IN-ENV', 'env'], [$report->jsonSerialize()['warnings'][0]['code'], $report->jsonSerialize()['warnings'][0]['category']]);
    }

    public function test_an_unreadable_size_warns_without_a_hint(): void
    {
        $this->seedSize('1X');
        $report = new RunReport(dryRun: true);

        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, [new SnsSettingUpgrade]))->run(new RunOptions(dryRun: true), null, $report));

        $json = $report->jsonSerialize();
        $this->assertSame([], (array) $json['env_hints']);
        $this->assertStringContainsString('could not be read as a size', $json['warnings'][0]['message']);
        $this->assertSame(['W-SETTING-UNREADABLE', 'env', null], [$json['warnings'][0]['code'], $json['warnings'][0]['category'], $json['warnings'][0]['count']]);
    }

    public function test_the_json_report_carries_a_console_tag_verbatim(): void
    {
        // Raw output: the formatter would throw on the unknown colour, as the human run's escaping shows.
        $this->seedSize('<fg=bogus>300K');
        $this->app->instance(UpgradeRunner::class, new UpgradeRunner(new InsertSelectCompiler, [new SnsSettingUpgrade]));

        $this->assertSame(0, Artisan::call('openpne:upgrade-from-3', ['--dry-run' => true, '--json' => true]));
        $output = Artisan::output();
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($report['dry_run']);
        $this->assertStringContainsString('image_max_filesize = <fg=bogus>300K is not copied', $report['warnings'][0]['message']);
        $this->assertStringNotContainsString('WARN', $output);
    }

    public function test_any_step_reading_sns_config_carries_the_notice(): void
    {
        $this->seedSize('300K');

        [$ok, $output] = $this->upgrade([new FriendFeatureUpgrade]);

        $this->assertTrue($ok);
        $this->assertStringContainsString('OPENPNE_IMAGE_MAX_UPLOAD_KB=300', $output);
    }

    public function test_a_run_without_an_sns_config_step_does_not_read_the_table(): void
    {
        $this->dropSourceTables();

        [$ok, $output] = $this->upgrade([]);

        $this->assertTrue($ok);
        $this->assertStringNotContainsString('image_max_filesize', $output);
    }

    public function test_a_source_missing_sns_config_still_aborts_gracefully(): void
    {
        $this->dropSourceTables();

        [$ok, $output] = $this->upgrade([new SnsSettingUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString('Aborted', $output);
        $this->assertStringNotContainsString('image_max_filesize', $output);
    }

    public function test_the_source_prefix_and_database_are_honoured(): void
    {
        $this->dropSourceTables();
        $this->createSourceTable(self::PREFIX);
        DB::table(self::PREFIX.'sns_config')->insert(['name' => 'image_max_filesize', 'value' => '512K']);

        [$ok, $output] = $this->upgrade(
            [new SnsSettingUpgrade],
            new RunOptions(sourcePrefix: self::PREFIX, sourceDatabase: DB::getDatabaseName(), dryRun: true),
        );

        $this->assertTrue($ok);
        $this->assertStringContainsString('OPENPNE_IMAGE_MAX_UPLOAD_KB=512', $output);
    }

    /**
     * @param  list<UpgradeStep>  $steps
     * @return array{bool, string}
     */
    private function upgrade(array $steps, ?RunOptions $options = null, bool $dryRun = true): array
    {
        $lines = [];
        $ok = (new UpgradeRunner(new InsertSelectCompiler, $steps))->run(
            $options ?? new RunOptions(dryRun: $dryRun),
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        return [$ok, implode("\n", $lines)];
    }

    private function seedSize(?string $value): void
    {
        DB::table('sns_config')->insert(['name' => 'image_max_filesize', 'value' => $value]);
    }

    // `plugin` beside it: the preflight requires it of every run reading sns_config (the theme pass).
    private function createSourceTable(string $prefix): void
    {
        foreach (['sns_config', 'plugin'] as $table) {
            $statement = SourceSchema::default()->createStatement($table, withoutForeignKeys: true);

            DB::statement(str_replace("CREATE TABLE `{$table}`", "CREATE TABLE `{$prefix}{$table}`", $statement));
        }
    }

    private function dropSourceTables(): void
    {
        foreach (['sns_config', 'plugin'] as $table) {
            DB::statement("DROP TABLE IF EXISTS `{$table}`");
            DB::statement('DROP TABLE IF EXISTS `'.self::PREFIX.$table.'`');
        }
    }

    private function seedTimelinePlugin(string $name, int $isEnabled): void
    {
        DB::table('plugin')->insert(['name' => $name, 'is_enabled' => $isEnabled, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
    }
}
