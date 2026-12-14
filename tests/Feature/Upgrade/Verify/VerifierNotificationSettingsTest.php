<?php

namespace Tests\Feature\Upgrade\Verify;

use App\Models\UpgradeState;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Steps\DirectMessageNewMailSettingUpgrade;
use App\Upgrade\Steps\DirectMessageNewOnlyFriendsMailSettingUpgrade;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use App\Upgrade\UpgradeStep;
use App\Upgrade\Verify\UpgradeVerifier;
use App\Upgrade\Verify\VerifyReport;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * Check A over `member_notification_settings`, which the generic step and the two direct-message
 * mail steps share; one gate row feeds both of the latter.
 */
class VerifierNotificationSettingsTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

    protected function sourceTables(): array
    {
        return ['member', 'member_config'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        [$gated, $chose] = [$this->activeMember()->getKey(), $this->activeMember()->getKey()];
        $rows = [
            [1, $gated, 'is_send_pc_notifyNewMessage_mail', '0'],
            [2, $gated, 'is_send_pc_diaryReplyPost_mail', '0'],
            [3, $chose, 'is_send_pc_messageNew_mail', '0'],
            [4, $chose, 'is_send_messageNew_web', '1'],
        ];
        foreach ($rows as [$id, $memberId, $name, $value]) {
            DB::table('member_config')->insert([
                'id' => $id, 'member_id' => $memberId, 'name' => $name, 'value' => $value,
                'name_value_hash' => md5($name.$value),
                'created_at' => '2018-03-04 12:34:56', 'updated_at' => '2019-06-07 01:02:03',
            ]);
        }

        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, $this->steps()))->run(new RunOptions));
    }

    public function test_each_step_counts_only_its_own_rows(): void
    {
        [$report, $out] = $this->verify();

        $this->assertFalse($report->failed(), $out);
        $this->assertStringContainsString('PASS MemberNotificationSettingUpgrade: 2 rows', $out);
        $this->assertStringContainsString('PASS DirectMessageNewMailSettingUpgrade: 2 rows', $out);
        $this->assertStringContainsString('PASS DirectMessageNewOnlyFriendsMailSettingUpgrade: 1 rows', $out);
    }

    public function test_a_force_restart_rerun_stays_clean(): void
    {
        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, $this->steps()))->run(new RunOptions(forceRestart: true)));

        [$report, $out] = $this->verify();

        $this->assertFalse($report->failed(), $out);
        $this->assertSame(5, DB::table('member_notification_settings')->count());
    }

    public function test_a_legacy_run_resumes_past_the_generic_step_only_if_this_build_ran_it(): void
    {
        // Pre-manifest state, stopped on the last step after this build completed the generic one.
        UpgradeState::query()->where('step_key', UpgradeRunner::EPOCH_KEY)->update(['metadata' => json_encode(['epoch' => UpgradeRunner::NAMING_EPOCH])]);
        UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->delete();
        UpgradeState::query()->where('step_key', 'DirectMessageNewOnlyFriendsMailSettingUpgrade')->update(['status' => UpgradeState::STATUS_FAILED, 'metadata' => null]);
        DB::table('member_notification_settings')->where('kind', 'direct_message_new_only_friends')->delete();
        $generic = UpgradeState::query()->where('step_key', 'MemberNotificationSettingUpgrade')->first();

        $generic->update(['metadata' => ['definition' => 'an older build']]);
        $runner = new UpgradeRunner(new InsertSelectCompiler, $this->steps());
        $this->assertSame(UpgradeRunner::LEGACY_SPLIT_MESSAGE, $runner->resumeVerdict()->reason);
        $this->assertFalse($runner->run(new RunOptions));

        $generic->update(['metadata' => ['definition' => (new MemberNotificationSettingUpgrade)->definition()]]);
        $this->assertTrue($runner->run(new RunOptions));
        [$report, $out] = $this->verify();
        $this->assertFalse($report->failed(), $out);
    }

    public function test_a_lost_gated_row_is_caught(): void
    {
        DB::table('member_notification_settings')->where('kind', 'direct_message_new_only_friends')->delete();

        [$report, $out] = $this->verify();

        $this->assertTrue($report->failed());
        $this->assertStringContainsString('FAIL DirectMessageNewOnlyFriendsMailSettingUpgrade', $out);
        $this->assertStringContainsString('PASS DirectMessageNewMailSettingUpgrade', $out);
    }

    /** @return array{0: VerifyReport, 1: string} */
    private function verify(): array
    {
        $lines = [];
        $report = (new UpgradeVerifier(new InsertSelectCompiler, $this->steps()))
            ->verify(new RunOptions, function (string $line) use (&$lines): void {
                $lines[] = $line;
            });

        return [$report, implode("\n", $lines)];
    }

    /** @return list<UpgradeStep> */
    private function steps(): array
    {
        return [new MemberNotificationSettingUpgrade, new DirectMessageNewMailSettingUpgrade, new DirectMessageNewOnlyFriendsMailSettingUpgrade];
    }
}
