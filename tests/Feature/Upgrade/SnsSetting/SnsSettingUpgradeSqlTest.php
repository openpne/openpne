<?php

namespace Tests\Feature\Upgrade\SnsSetting;

use App\Support\SnsSettingKey;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceSchema;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\SnsSettingUpgrade;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * The sns_config → sns_settings copy: display settings carry over, gadget layout keys are renamed,
 * and the security/unknown keys are not migrated (a security key's OpenPNE 3 value must not
 * silently override its fail-closed default).
 */
class SnsSettingUpgradeSqlTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['sns_config', 'plugin', 'gadget', 'navigation'];
    }

    public function test_migrates_display_settings_verbatim(): void
    {
        $this->seedConfig('sns_name', 'My SNS');
        $this->seedConfig('sns_title', 'Welcome');
        $this->seedConfig('admin_mail_address', 'admin@example.test');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'sns_name', 'value' => 'My SNS']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'sns_title', 'value' => 'Welcome']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'admin_mail_address', 'value' => 'admin@example.test']);
    }

    public function test_migrates_gadget_layout_with_key_remap(): void
    {
        $this->seedConfig('home_layout', 'layoutB');
        $this->seedConfig('profile_layout', 'layoutC');
        $this->seedConfig('login_layout', 'layoutA');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'gadget_home_layout', 'value' => 'layoutB']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'gadget_profile_layout', 'value' => 'layoutC']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'gadget_login_layout', 'value' => 'layoutA']);
    }

    public function test_migrates_design_settings_verbatim(): void
    {
        $this->seedConfig('customizing_css', '#logo { color: red; }');
        $this->seedConfig('pc_html_head', '<meta name="x" content="y">');
        $this->seedConfig('pc_html_bottom2', '<script>analytics()</script>');
        $this->seedConfig('footer_before', 'Guest footer');
        $this->seedConfig('footer_after', 'Member footer');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'customizing_css', 'value' => '#logo { color: red; }']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'pc_html_head', 'value' => '<meta name="x" content="y">']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'pc_html_bottom2', 'value' => '<script>analytics()</script>']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_before', 'value' => 'Guest footer']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after', 'value' => 'Member footer']);
    }

    public function test_migrates_the_policy_bodies_verbatim(): void
    {
        // Verbatim here, Markdown later: the walk copies the text and the post-walk
        // SitePolicyMarkdownTransform is what reformats it.
        $this->seedConfig('user_agreement', "第1条(適用)\n本規約は…");
        $this->seedConfig('privacy_policy', '<h2>取得する情報</h2>');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'user_agreement', 'value' => "第1条(適用)\n本規約は…"]);
        $this->assertDatabaseHas('sns_settings', ['key' => 'privacy_policy', 'value' => '<h2>取得する情報</h2>']);
    }

    public function test_migrates_the_web_public_age_setting(): void
    {
        $this->seedConfig('is_allow_web_public_flag_age', '1');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'allow_web_public_age', 'value' => '1']);
    }

    public function test_migrates_the_web_public_diary_setting(): void
    {
        // Off is the case that matters: OpenPNE 4 defaults this one ON, so an OpenPNE 3 site that
        // disabled web-public diaries would silently regain them if the row did not carry over.
        $this->seedConfig('op_diary_plugin_use_open_diary', '0');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_allow_web_public', 'value' => '0']);
    }

    public function test_migrates_the_board_comment_reply_switches(): void
    {
        $this->seedConfig('op_community_topic_plugin_community_topic_comment_reply', '1');
        $this->seedConfig('op_community_topic_plugin_community_event_comment_reply', '1');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'group_topic_comment_reply', 'value' => '1']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'group_event_comment_reply', 'value' => '1']);
    }

    public function test_migrates_the_posting_switch_and_the_diary_search_settings(): void
    {
        // Off is the case that matters for the two default-on switches: a site that had closed
        // posting or search would silently reopen if the row did not carry over.
        $this->seedConfig('is_allow_post_activity', '0');
        $this->seedConfig('op_diary_plugin_search_enable', '0');
        $this->seedConfig('op_diary_plugin_search_period_enable', '1');
        $this->seedConfig('op_diary_plugin_search_period', '7');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'timeline_posting_enabled', 'value' => '0']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_search_enabled', 'value' => '0']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_search_period_enabled', 'value' => '1']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_search_period_days', 'value' => '7']);
    }

    /** @return array<string, array{list<array{string, int}>, ?string, ?string}> */
    public static function timelinePluginRows(): array
    {
        return [
            'the plugin enabled' => [[['opTimelinePlugin', 1]], null, null],
            'the plugin enabled, its name in another case' => [[['OPTIMELINEPLUGIN', 1]], null, null],
            'the plugin enabled by a value other than 1' => [[['opTimelinePlugin', 2]], null, null],
            'another plugin switched off' => [[['opDiaryPlugin', 0], ['opTimelinePlugin', 1]], null, null],
            'the plugin switched off' => [[['opTimelinePlugin', 0]], '0', '0'],
            'the plugin switched off, its name in another case' => [[['OPTIMELINEPLUGIN', 0]], '0', '0'],
            'no plugin row' => [[], '0', null],
            'only another plugin enabled' => [[['opDiaryPlugin', 1]], '0', null],
        ];
    }

    /**
     * No row splits the two: the unit flag reads it as on, the posting row is still copied.
     *
     * @param  list<array{string, int}>  $plugins
     */
    #[DataProvider('timelinePluginRows')]
    public function test_the_posting_switch_is_left_out_only_where_the_timeline_plugin_shows_enabled(array $plugins, ?string $posting, ?string $unit): void
    {
        foreach ($plugins as [$name, $isEnabled]) {
            $this->seedPlugin($name, $isEnabled);
        }
        $this->seedConfig('is_allow_post_activity', '0');
        $this->seedConfig('sns_name', 'Beside it');

        $this->runUpgrade();
        DB::statement((new InsertSelectCompiler)->compile(new PluginFeatureUpgrade));

        $this->assertSame($posting, DB::table('sns_settings')->where('key', 'timeline_posting_enabled')->value('value'));
        $this->assertSame($unit, DB::table('sns_settings')->where('key', 'feature_timeline_enabled')->value('value'));
        $this->assertDatabaseHas('sns_settings', ['key' => 'sns_name', 'value' => 'Beside it']);
    }

    public function test_an_enabled_timeline_plugin_leaves_out_every_spelling_and_value_of_the_posting_row(): void
    {
        // The key CASE matches the name under the source collation, so the exclusion must too.
        $this->seedPlugin(PluginFeatureUpgrade::TIMELINE_PLUGIN, 1);
        $this->seedConfig('IS_ALLOW_POST_ACTIVITY', '0');

        $this->runUpgrade();

        $this->assertDatabaseMissing('sns_settings', ['key' => 'timeline_posting_enabled']);

        DB::table('sns_config')->delete();
        $this->seedConfig('is_allow_post_activity', '1');

        $this->runUpgrade();

        $this->assertDatabaseMissing('sns_settings', ['key' => 'timeline_posting_enabled']);
    }

    public function test_the_posting_switch_reads_a_prefixed_plugin_table_qualified_by_its_database(): void
    {
        DB::statement('DROP TABLE IF EXISTS `op3_plugin`');
        DB::statement(str_replace('CREATE TABLE `plugin`', 'CREATE TABLE `op3_plugin`', SourceSchema::default()->createStatement('plugin', withoutForeignKeys: true)));
        DB::statement('DROP TABLE IF EXISTS `op3_sns_config`');
        DB::statement(str_replace('CREATE TABLE `sns_config`', 'CREATE TABLE `op3_sns_config`', SourceSchema::default()->createStatement('sns_config', withoutForeignKeys: true)));

        try {
            // Only the prefixed plugin table says enabled; the unprefixed one has no row.
            DB::table('op3_plugin')->insert(['name' => 'opTimelinePlugin', 'is_enabled' => 1, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
            DB::table('op3_sns_config')->insert(['name' => 'is_allow_post_activity', 'value' => '0']);

            DB::statement((new InsertSelectCompiler)->compile(new SnsSettingUpgrade, 'op3_', '', DB::getDatabaseName()));

            $this->assertDatabaseMissing('sns_settings', ['key' => 'timeline_posting_enabled']);
        } finally {
            DB::statement('DROP TABLE IF EXISTS `op3_plugin`');
            DB::statement('DROP TABLE IF EXISTS `op3_sns_config`');
        }
    }

    public function test_rewrites_the_profile_policy_codes_and_copies_an_unknown_one_verbatim(): void
    {
        foreach (['', '0', '1', '4', '9'] as $code) {
            DB::table('sns_config')->delete();
            DB::table('sns_settings')->whereIn('key', ['profile_visibility_policy', 'sns_name'])->delete();
            $this->seedConfig('is_allow_config_public_flag_profile_page', $code);
            // The sibling verbatim key proves the value CASE leaves every other row untouched.
            $this->seedConfig('sns_name', 'Verbatim '.$code);

            $this->runUpgrade();

            $expected = ['' => 'member_choice', '0' => 'member_choice', '1' => 'members', '4' => 'web', '9' => '9'][$code];
            $this->assertDatabaseHas('sns_settings', ['key' => 'profile_visibility_policy', 'value' => $expected]);
            $this->assertDatabaseHas('sns_settings', ['key' => 'sns_name', 'value' => 'Verbatim '.$code]);
        }
    }

    public function test_a_trailing_space_keeps_a_code_out_of_the_map(): void
    {
        // The three codes a PAD SPACE collation would equate with '', '0' and '4'.
        foreach ([' ', '0 ', '4 '] as $code) {
            DB::table('sns_config')->delete();
            DB::table('sns_settings')->where('key', 'profile_visibility_policy')->delete();
            $this->seedConfig('is_allow_config_public_flag_profile_page', $code);

            $this->runUpgrade();

            $this->assertSame($code, DB::table('sns_settings')->where('key', 'profile_visibility_policy')->value('value'));
        }
    }

    public function test_does_not_migrate_security_or_unknown_keys(): void
    {
        $this->seedConfig('is_use_captcha', '0');   // security key — excluded so it cannot weaken the fail-closed default
        $this->seedConfig('enable_pc', '1');         // obsolete in OpenPNE 4
        $this->seedConfig('some_plugin_config', 'x'); // unrecognised custom config

        // sns_settings carries a test baseline (Tests\TestCase seeds the auth keys), so assert the
        // upgrade adds nothing rather than an absolute count.
        $before = DB::table('sns_settings')->count();
        $this->runUpgrade();

        $this->assertSame($before, DB::table('sns_settings')->count());
    }

    public function test_a_null_value_read_through_op_config_is_left_to_the_openpne4_default(): void
    {
        $this->seedConfig('sns_name', null);
        $this->seedConfig('is_allow_web_public_flag_age', null);
        $this->seedConfig('sns_title', 'Welcome');

        $this->runUpgrade();

        $this->assertDatabaseMissing('sns_settings', ['key' => 'sns_name']);
        $this->assertDatabaseMissing('sns_settings', ['key' => 'allow_web_public_age']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'sns_title', 'value' => 'Welcome']);
    }

    /** OpenPNE 3 rendered a NULL footer as empty and tested a NULL switch as off; the default would reverse both. */
    public function test_a_null_value_openpne3_read_directly_is_kept_as_empty(): void
    {
        $this->seedConfig('footer_after', null);
        $this->seedConfig('op_diary_plugin_use_open_diary', null);

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'footer_after', 'value' => '']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_allow_web_public', 'value' => '']);
    }

    private function runUpgrade(): void
    {
        DB::statement((new InsertSelectCompiler)->compile(new SnsSettingUpgrade));
    }

    private function seedConfig(string $name, ?string $value): void
    {
        DB::table('sns_config')->insert(['name' => $name, 'value' => $value]);
    }

    private function seedPlugin(string $name, int $isEnabled): void
    {
        DB::table('plugin')->insert(['name' => $name, 'is_enabled' => $isEnabled, 'created_at' => '2018-01-02 03:04:05', 'updated_at' => '2018-01-02 03:04:05']);
    }

    public function test_migrates_the_update_activity_switches(): void
    {
        $this->seedConfig('op_diary_plugin_update_activity', '1');
        $this->seedConfig('op_community_topic_plugin_update_activity', '0');

        $this->runUpgrade();

        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_auto_timeline_post', 'value' => '1']);
        $this->assertDatabaseHas('sns_settings', ['key' => 'group_auto_timeline_post', 'value' => '0']);
    }

    public function test_a_null_update_activity_row_is_left_to_the_off_default(): void
    {
        // OpenPNE 3 read the row through SnsConfigTable::get($name, false), so NULL was off, like no row.
        $this->seedConfig('op_diary_plugin_update_activity', null);

        $this->runUpgrade();

        $this->assertDatabaseMissing('sns_settings', ['key' => 'diary_auto_timeline_post']);
        $this->assertFalse(SnsSettingKey::DiaryAutoTimelinePost->decode(null));
    }

    /** stampedTargetRows() counts only absent and NULL rows, so a form default here would read as target drift in verify. */
    public function test_a_key_left_out_for_its_plugin_has_no_form_default(): void
    {
        foreach (array_keys((new SnsSettingUpgrade)->unreadUnderPlugin()) as $stored) {
            $this->assertNull(SnsSettingKey::from($stored)->op3FormDefault(), $stored);
        }
    }
}
