<?php

namespace Tests\Feature\Upgrade\Member;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\DirectMessageNewMailSettingUpgrade;
use App\Upgrade\Steps\DirectMessageNewOnlyFriendsMailSettingUpgrade;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class DirectMessageMailSettingUpgradeSqlTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

    private const GATE = 'is_send_pc_notifyNewMessage_mail';

    private int $memberId;

    protected function sourceTables(): array
    {
        return ['member', 'member_config'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->memberId = $this->activeMember()->getKey();
    }

    public function test_the_stock_mail_settings_opt_out_stops_both_direct_message_mails(): void
    {
        $this->seedConfig(1, $this->memberId, self::GATE, '0');

        $this->runUpgrade();

        $this->assertSame([
            'direct_message_new:mail' => 0,
            'direct_message_new_only_friends:mail' => 0,
        ], $this->settings($this->memberId));
    }

    public function test_the_gate_overrides_an_enabled_kind_key_without_a_second_row(): void
    {
        $this->seedConfig(1, $this->memberId, 'is_send_pc_messageNew_mail', '1');
        $this->seedConfig(2, $this->memberId, 'is_send_pc_messageNewOnlyFriends_mail', '1');
        $this->seedConfig(3, $this->memberId, self::GATE, '0');

        $this->runUpgrade();

        $this->assertSame([
            'direct_message_new:mail' => 0,
            'direct_message_new_only_friends:mail' => 0,
        ], $this->settings($this->memberId));
    }

    public function test_the_gate_closes_the_kind_that_has_no_key_of_its_own(): void
    {
        $this->seedConfig(1, $this->memberId, 'is_send_pc_messageNew_mail', '1');
        $this->seedConfig(2, $this->memberId, self::GATE, '0');
        $friendsOnly = $this->activeMember()->getKey();
        $this->seedConfig(3, $friendsOnly, 'is_send_pc_messageNewOnlyFriends_mail', '1');
        $this->seedConfig(4, $friendsOnly, self::GATE, '0');

        $this->runUpgrade();

        $closed = ['direct_message_new:mail' => 0, 'direct_message_new_only_friends:mail' => 0];
        $this->assertSame($closed, $this->settings($this->memberId));
        $this->assertSame($closed, $this->settings($friendsOnly));
    }

    public function test_an_open_gate_leaves_the_kind_keys_as_they_were(): void
    {
        $this->seedConfig(1, $this->memberId, 'is_send_pc_messageNew_mail', '0');
        $this->seedConfig(2, $this->memberId, 'is_send_pc_messageNewOnlyFriends_mail', '1');
        $this->seedConfig(3, $this->memberId, self::GATE, '1');

        $this->runUpgrade();

        $this->assertSame([
            'direct_message_new:mail' => 0,
            'direct_message_new_only_friends:mail' => 1,
        ], $this->settings($this->memberId));
    }

    public function test_an_open_gate_alone_writes_no_row(): void
    {
        $this->seedConfig(1, $this->memberId, self::GATE, '1');

        $this->runUpgrade();

        $this->assertSame([], $this->settings($this->memberId));
    }

    public function test_the_latest_gate_row_decides(): void
    {
        [$reopened, $closed] = [$this->memberId, $this->activeMember()->getKey()];
        $this->seedConfig(10, $reopened, self::GATE, '0');
        $this->seedConfig(20, $reopened, self::GATE, '1');
        $this->seedConfig(11, $reopened, 'is_send_pc_messageNew_mail', '1');
        $this->seedConfig(30, $closed, self::GATE, '1');
        $this->seedConfig(40, $closed, self::GATE, '0');

        $this->runUpgrade();

        $this->assertSame(['direct_message_new:mail' => 1], $this->settings($reopened));
        $this->assertSame([
            'direct_message_new:mail' => 0,
            'direct_message_new_only_friends:mail' => 0,
        ], $this->settings($closed));
    }

    public function test_the_gate_closes_only_on_exactly_zero_under_exactly_its_name(): void
    {
        // The source collation pads and folds case; OpenPNE 3 matched the name as a PHP key and read '0 ' as true.
        [$padded, $paddedAlone, $folded] = [$this->memberId, $this->activeMember()->getKey(), $this->activeMember()->getKey()];
        $this->seedConfig(1, $padded, 'is_send_pc_messageNew_mail', '1');
        $this->seedConfig(2, $padded, self::GATE, '0 ');
        $this->seedConfig(3, $paddedAlone, self::GATE, '0 ');
        $this->seedConfig(4, $folded, strtoupper(self::GATE), '0');

        $this->runUpgrade();

        $this->assertSame(['direct_message_new:mail' => 1], $this->settings($padded));
        $this->assertSame([], $this->settings($paddedAlone));
        $this->assertSame([], $this->settings($folded));
    }

    public function test_the_latest_kind_row_wins_for_a_duplicated_name(): void
    {
        $this->seedConfig(10, $this->memberId, 'is_send_pc_messageNew_mail', '0');
        $this->seedConfig(20, $this->memberId, 'is_send_pc_messageNew_mail', '1');

        $this->runUpgrade();

        $this->assertSame(['direct_message_new:mail' => 1], $this->settings($this->memberId));
    }

    public function test_one_members_gate_does_not_reach_another(): void
    {
        $other = $this->activeMember()->getKey();
        $this->seedConfig(1, $this->memberId, self::GATE, '0');
        $this->seedConfig(2, $other, 'is_send_pc_messageNew_mail', '1');

        $this->runUpgrade();

        $this->assertSame(['direct_message_new:mail' => 1], $this->settings($other));
    }

    public function test_the_web_channel_is_not_gated(): void
    {
        // The gate is a mail template's key; OpenPNE 3 read it only before sending the mail.
        $this->seedConfig(1, $this->memberId, 'is_send_messageNew_web', '1');
        $this->seedConfig(2, $this->memberId, self::GATE, '0');

        $this->runUpgrade();

        $this->assertSame([
            'direct_message_new:mail' => 0,
            'direct_message_new:web' => 1,
            'direct_message_new_only_friends:mail' => 0,
        ], $this->settings($this->memberId));
    }

    private function runUpgrade(): void
    {
        foreach ([new MemberNotificationSettingUpgrade, new DirectMessageNewMailSettingUpgrade, new DirectMessageNewOnlyFriendsMailSettingUpgrade] as $step) {
            DB::statement((new InsertSelectCompiler)->compile($step));
        }
    }

    /** @return array<string, int> "kind:channel" => is_enabled, sorted */
    private function settings(int $memberId): array
    {
        $rows = DB::table('member_notification_settings')->where('member_id', $memberId)->get();
        $out = [];
        foreach ($rows as $row) {
            $out["{$row->kind}:{$row->channel}"] = (int) $row->is_enabled;
        }
        ksort($out);

        return $out;
    }

    private function seedConfig(int $id, int $memberId, string $name, string $value): void
    {
        DB::table('member_config')->insert([
            'id' => $id,
            'member_id' => $memberId,
            'name' => $name,
            'value' => $value,
            'name_value_hash' => md5($name.$value),
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }
}
