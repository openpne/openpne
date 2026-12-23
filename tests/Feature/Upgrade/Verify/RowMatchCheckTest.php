<?php

namespace Tests\Feature\Upgrade\Verify;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Steps\FriendFeatureUpgrade;
use App\Upgrade\Steps\FriendRequestUpgrade;
use App\Upgrade\Steps\FriendshipUpgrade;
use App\Upgrade\Steps\MemberBlockUpgrade;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use App\Upgrade\Steps\MemberPreferenceUpgrade;
use App\Upgrade\Steps\PluginFeatureUpgrade;
use App\Upgrade\Steps\SnsSettingUpgrade;
use App\Upgrade\UpgradeStep;
use App\Upgrade\Verify\UpgradeVerifier;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/** Every change here keeps each table's row count, so only a comparison of the rows themselves can see it. */
class RowMatchCheckTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

    private const STAMP = '2015-01-01 00:00:00';

    private int $a;

    private int $b;

    private int $c;

    /** @var list<string> */
    private array $runLines = [];

    protected function sourceTables(): array
    {
        $tables = ['member'];
        foreach ($this->steps() as $step) {
            $tables = [...$tables, ...$step->readSourceTables()];
        }

        return array_values(array_unique($tables));
    }

    protected function setUp(): void
    {
        parent::setUp();

        [$this->a, $this->b, $this->c] = array_map(static fn ($member): int => $member->id, $this->activeMembers(3));
        $this->relate($this->a, $this->b, 'is_friend');
        $this->relate($this->b, $this->a, 'is_friend');
        $this->relate($this->c, $this->a, 'is_friend_pre');
        $this->relate($this->b, $this->c, 'is_access_block');

        $this->memberConfig($this->a, 'age_public_flag', '3');
        $this->memberConfig($this->b, 'age_public_flag', '1');
        $this->memberConfig($this->a, 'is_send_pc_diaryReplyPost_mail', '0');
        $this->memberConfig($this->b, 'is_send_pc_diaryReplyPost_mail', '1');

        $this->snsConfig('sns_title', '交流サイト ');
        $this->snsConfig('customizing_css', null);
        $this->snsConfig('is_allow_config_public_flag_profile_page', '4');
        $this->snsConfig('user_agreement', "<b>規約</b>\n* 1");
        $this->snsConfig('pc_html_top', '<p>top</p>');
        $this->snsConfig('enable_registration', '0');
        DB::table('plugin')->insert(['name' => 'opDiaryPlugin', 'is_enabled' => 0, 'created_at' => self::STAMP, 'updated_at' => self::STAMP]);
    }

    public function test_a_clean_upgrade_passes(): void
    {
        $this->upgrade();
        $out = $this->verify();

        $this->assertStringNotContainsString('FAIL', $out);
        foreach ($this->steps() as $step) {
            $this->assertStringContainsString('PASS rows:'.class_basename($step).':', $out);
        }
        $this->assertStringContainsString('PASS friend_pairs: every friendship is there from both sides', $out);
        $this->assertStringContainsString('PASS registration_mode: closed, as OpenPNE 3 had it', $out);
    }

    public function test_a_reversed_block_and_a_swapped_friend_fail(): void
    {
        $this->upgrade();
        DB::table('member_blocks')->update(['blocker_id' => $this->c, 'blocked_id' => $this->b]);
        DB::table('friend_requests')->update(['requester_id' => $this->a, 'target_id' => $this->c]);
        DB::table('friendships')->where('member_id', $this->a)->update(['friend_id' => $this->c]);
        $out = $this->verify();

        $this->assertStringContainsString("FAIL rows:MemberBlockUpgrade: 1 row(s) are not in member_blocks with the blocker_id, blocked_id OpenPNE 3 gives them (blocker_id={$this->b} blocked_id={$this->c})", $out);
        $this->assertStringContainsString("FAIL rows:FriendRequestUpgrade: 1 row(s) are not in friend_requests with the requester_id, target_id OpenPNE 3 gives them (requester_id={$this->c} target_id={$this->a})", $out);
        $this->assertStringContainsString("FAIL rows:FriendshipUpgrade: 1 row(s) are not in friendships with the member_id, friend_id OpenPNE 3 gives them (member_id={$this->a} friend_id={$this->b})", $out);
        $this->assertStringContainsString("FAIL friend_pairs: 2 friendship(s) are there from one side only (e.g. member→friend {$this->a}→{$this->c}, {$this->b}→{$this->a})", $out);
        $this->assertStringContainsString('PASS MemberBlockUpgrade: 1 rows', $out);
        $this->assertStringContainsString('PASS FriendshipUpgrade: 2 rows', $out);
    }

    public function test_values_swapped_between_members_fail(): void
    {
        $this->upgrade();
        DB::table('member_preferences')->update(['value' => DB::raw("CASE `value` WHEN '3' THEN '1' ELSE '3' END")]);
        DB::table('member_notification_settings')->update(['is_enabled' => DB::raw('1 - `is_enabled`')]);
        $out = $this->verify();

        $this->assertStringContainsString('PASS audience:MemberPreferenceUpgrade.value', $out);
        $this->assertStringContainsString("FAIL rows:MemberPreferenceUpgrade: 2 row(s) are not in member_preferences with the member_id, key, value OpenPNE 3 gives them (member_id={$this->a} key=age_visibility; member_id={$this->b} key=age_visibility)", $out);
        $this->assertStringContainsString('FAIL rows:MemberNotificationSettingUpgrade: 2 row(s)', $out);
    }

    public function test_a_setting_changed_on_either_side_fails_by_name_and_without_its_value(): void
    {
        $this->upgrade();
        DB::table('sns_settings')->where('key', 'sns_title')->update(['value' => '別の名前']);
        DB::table('sns_config')->where('name', 'pc_html_top')->update(['value' => '<p>changed</p>']);
        DB::table('sns_config')->where('name', 'enable_registration')->update(['value' => '3']);
        DB::table('plugin')->update(['name' => 'opMessagePlugin']);
        $out = $this->verify();

        $this->assertStringContainsString('FAIL rows:SnsSettingUpgrade: 2 row(s) are not in sns_settings with the key, value OpenPNE 3 gives them (key=pc_html_top; key=sns_title)', $out);
        $this->assertStringNotContainsString('changed</p>', $out);
        $this->assertStringContainsString('FAIL rows:PluginFeatureUpgrade: 1 row(s)', $out);
        $this->assertStringContainsString('FAIL registration_mode: registration is closed where OpenPNE 3 gives invite', $out);
        $this->assertStringContainsString('PASS SnsSettingUpgrade: ', $out);
    }

    public function test_an_edited_policy_and_a_mode_chosen_where_the_source_was_unreadable_pass(): void
    {
        DB::table('sns_config')->where('name', 'enable_registration')->update(['value' => 'x']);
        $this->upgrade();
        DB::table('sns_settings')->where('key', 'user_agreement')->update(['value' => 'reviewed']);
        DB::table('sns_settings')->where('key', 'registration_mode')->update(['value' => 'open']);
        $out = $this->verify();

        $this->assertStringNotContainsString('FAIL', $out);
        $this->assertStringContainsString("PASS registration_mode: open (OpenPNE 3's enable_registration does not decide it", $out);
    }

    public function test_a_timeline_switch_the_run_told_the_operator_to_check_passes_either_way(): void
    {
        $this->snsConfig('is_allow_post_activity', '0'); // and no opTimelinePlugin row: W-SETTING-PLUGIN-UNRECORDED
        $this->upgrade();
        $this->assertSame(1, DB::table('sns_settings')->where('key', 'timeline_posting_enabled')->update(['value' => '1']));

        $this->assertStringNotContainsString('FAIL', $this->verify());

        // On in the source, the run asked for nothing.
        DB::table('sns_config')->where('name', 'is_allow_post_activity')->update(['value' => '1']);
        DB::table('sns_settings')->where('key', 'timeline_posting_enabled')->update(['value' => '0']);
        $this->assertStringContainsString('(key=timeline_posting_enabled)', $this->verify());
    }

    public function test_a_value_a_settings_page_wrote_in_its_own_form_passes_and_every_changed_setting_is_named(): void
    {
        $this->snsConfig('op_diary_plugin_use_open_diary', null);
        foreach (['pc_html_top2', 'pc_html_bottom', 'pc_html_bottom2', 'footer_before', 'footer_after'] as $name) {
            $this->snsConfig($name, 'x');
        }
        $this->upgrade();
        $this->assertSame(1, DB::table('sns_settings')->where('key', 'diary_allow_web_public')->where('value', '')->update(['value' => '0']));
        $this->assertStringNotContainsString('FAIL', $this->verify());

        // The site reads '2' as closed, so a stored '1' opens it.
        DB::table('sns_config')->where('name', 'op_diary_plugin_use_open_diary')->update(['value' => '2']);
        DB::table('sns_settings')->where('key', 'diary_allow_web_public')->update(['value' => '1']);
        $this->assertStringContainsString('(key=diary_allow_web_public)', $this->verify());
        DB::table('sns_settings')->where('key', 'diary_allow_web_public')->update(['value' => '0']);

        DB::table('sns_settings')->where('value', 'x')->update(['value' => 'y']);
        DB::table('sns_settings')->where('key', 'sns_title')->update(['value' => 'y']);
        $this->assertStringContainsString('6 row(s) are not in sns_settings with the key, value OpenPNE 3 gives them (key=footer_after; key=footer_before; key=pc_html_bottom; key=pc_html_bottom2; key=pc_html_top2; key=sns_title)', $this->verify());
    }

    public function test_a_friendship_one_sided_in_the_source_is_warned_of_then_fails(): void
    {
        $this->inactiveSourceMember(9001);
        $this->relate($this->a, 9001, 'is_friend'); // an invitation's half; the upgrade drops it
        $this->relate($this->a, $this->c, 'is_friend');
        DB::table('member_relationship')->where('member_id_from', $this->c)->update(['is_friend' => 0]);

        $this->upgrade();
        $warning = implode("\n", preg_grep('/W-FRIEND-ONE-WAY/', $this->runLines));
        $this->assertStringContainsString("source has 1 friendship(s) recorded from one side only (e.g. member→friend {$this->a}→{$this->c})", $warning);

        $out = $this->verify();
        $this->assertStringContainsString("FAIL friend_pairs: 1 friendship(s) are there from one side only (e.g. member→friend {$this->a}→{$this->c})", $out);
        $this->assertSame(1, substr_count($out, 'FAIL'), $out);
    }

    private function upgrade(): void
    {
        $ok = (new UpgradeRunner(new InsertSelectCompiler, $this->steps()))->run(new RunOptions, function (string $line): void {
            $this->runLines[] = $line;
        });
        $this->assertTrue($ok, implode("\n", $this->runLines));
    }

    private function verify(): string
    {
        $lines = [];
        (new UpgradeVerifier(new InsertSelectCompiler, $this->steps()))->verify(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        return implode("\n", $lines);
    }

    /** @return list<UpgradeStep> */
    private function steps(): array
    {
        return [new FriendshipUpgrade, new FriendRequestUpgrade, new MemberBlockUpgrade, new MemberPreferenceUpgrade,
            new MemberNotificationSettingUpgrade, new SnsSettingUpgrade, new FriendFeatureUpgrade, new PluginFeatureUpgrade];
    }

    private function relate(int $from, int $to, string $flag): void
    {
        DB::table('member_relationship')->insertOrIgnore(['member_id_from' => $from, 'member_id_to' => $to, $flag => 1, 'created_at' => self::STAMP, 'updated_at' => self::STAMP]);
    }

    private function memberConfig(int $memberId, string $name, string $value): void
    {
        DB::table('member_config')->insert(['member_id' => $memberId, 'name' => $name, 'value' => $value,
            'name_value_hash' => md5("{$name},{$value}"), 'created_at' => self::STAMP, 'updated_at' => self::STAMP]);
    }

    private function snsConfig(string $name, ?string $value): void
    {
        DB::table('sns_config')->insert(['name' => $name, 'value' => $value]);
    }
}
