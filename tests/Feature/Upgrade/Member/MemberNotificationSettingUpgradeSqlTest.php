<?php

namespace Tests\Feature\Upgrade\Member;

use App\Models\Member;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * The member_config → member_notification_settings step, with a target member created first so
 * the member_id FK resolves.
 */
class MemberNotificationSettingUpgradeSqlTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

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

    public function test_maps_both_channels_of_a_kind_to_their_rows(): void
    {
        $this->seedConfig(1, $this->memberId, 'is_send_diaryReplyPost_web', '0');
        $this->seedConfig(2, $this->memberId, 'is_send_pc_diaryReplyPost_mail', '1');

        $this->runUpgrade();

        $this->assertDatabaseHas('member_notification_settings', [
            'member_id' => $this->memberId, 'kind' => 'diary_reply_post', 'channel' => 'web', 'is_enabled' => 0,
        ]);
        $this->assertDatabaseHas('member_notification_settings', [
            'member_id' => $this->memberId, 'kind' => 'diary_reply_post', 'channel' => 'mail', 'is_enabled' => 1,
        ]);
    }

    public function test_leaves_the_direct_message_mail_keys_to_their_own_step(): void
    {
        $this->seedConfig(1, $this->memberId, 'is_send_messageNew_web', '0');
        $this->seedConfig(2, $this->memberId, 'is_send_pc_messageNew_mail', '0');
        $this->seedConfig(3, $this->memberId, 'is_send_pc_messageNewOnlyFriends_mail', '0');

        $this->runUpgrade();

        $this->assertSame(
            [['direct_message_new', 'web']],
            DB::table('member_notification_settings')->get(['kind', 'channel'])->map(static fn ($row): array => [$row->kind, $row->channel])->all(),
        );
    }

    public function test_zero_is_the_only_opt_out(): void
    {
        // The source form wrote '0'/'1', but the fail-open read treated anything but '0' as on.
        $this->seedConfig(1, $this->memberId, 'is_send_friendLinkConfirm_web', '0');
        $this->seedConfig(2, $this->memberId, 'is_send_pc_friendLinkConfirm_mail', 'garbage');

        $this->runUpgrade();

        $this->assertDatabaseHas('member_notification_settings', [
            'kind' => 'friend_link_confirm', 'channel' => 'web', 'is_enabled' => 0,
        ]);
        $this->assertDatabaseHas('member_notification_settings', [
            'kind' => 'friend_link_confirm', 'channel' => 'mail', 'is_enabled' => 1,
        ]);
    }

    public function test_unwired_kinds_import_too(): void
    {
        // One-shot upgrade: an unwired kind's opt-out must survive regardless of whether a sender exists.
        $this->seedConfig(1, $this->memberId, 'is_send_pc_timelineNewPost_mail', '0');

        $this->runUpgrade();

        $this->assertDatabaseHas('member_notification_settings', [
            'kind' => 'timeline_new_post', 'channel' => 'mail', 'is_enabled' => 0,
        ]);
    }

    public function test_latest_row_wins_for_a_duplicated_name(): void
    {
        $this->seedConfig(10, $this->memberId, 'is_send_diaryReplyPost_web', '1'); // older
        $this->seedConfig(20, $this->memberId, 'is_send_diaryReplyPost_web', '0'); // newer

        $this->runUpgrade();

        $this->assertSame(1, DB::table('member_notification_settings')->count());
        $this->assertDatabaseHas('member_notification_settings', [
            'kind' => 'diary_reply_post', 'channel' => 'web', 'is_enabled' => 0,
        ]);
    }

    public function test_unregistered_names_are_not_migrated(): void
    {
        // Unknown is_send_ shapes (custom keys) and non-catalog names stay behind.
        $this->seedConfig(1, $this->memberId, 'is_send_customThing_web', '0');
        $this->seedConfig(2, $this->memberId, 'is_send_pc_birthday_mail', '0'); // dropped: OpenPNE 4 sends no birthday mail
        $this->seedConfig(3, $this->memberId, 'language', 'ja_JP');

        $this->runUpgrade();

        $this->assertSame(0, DB::table('member_notification_settings')->count());
    }

    public function test_the_friend_accepted_mail_follows_the_switch_of_the_address_that_becomes_the_email(): void
    {
        $both = $this->activeMember()->getKey();
        $blankPc = $this->activeMember()->getKey();
        // No mobile row: OpenPNE 3 mailed the phone whatever the PC switch said, so no row is written and the default stays on.
        $onlyPcSwitch = $this->activeMember()->getKey();
        // OpenPNE 4 has no email for these until they set one; the choice they made has to be there then.
        $noAddress = $this->activeMember()->getKey();
        $blankMobile = $this->activeMember()->getKey();
        foreach ([
            [$this->memberId, 'mobile_address', 'm@example.com'],
            [$this->memberId, 'is_send_pc_friendLinkComplete_mail', '1'],
            [$this->memberId, 'is_send_mobile_friendLinkComplete_mail', '1'],
            [$this->memberId, 'is_send_mobile_friendLinkComplete_mail', '0'],
            [$both, 'pc_address', 'p@example.com'],
            [$both, 'is_send_pc_friendLinkComplete_mail', '1'],
            [$both, 'is_send_mobile_friendLinkComplete_mail', '0'],
            [$blankPc, 'pc_address', 'old@example.com'],
            [$blankPc, 'pc_address', ''],
            [$blankPc, 'mobile_address', 'b@example.com'],
            [$blankPc, 'is_send_mobile_friendLinkComplete_mail', '0'],
            [$onlyPcSwitch, 'mobile_address', 'n@example.com'],
            [$onlyPcSwitch, 'is_send_pc_friendLinkComplete_mail', '0'],
            [$onlyPcSwitch, 'is_send_mobile_birthday_mail', '0'],
            [$noAddress, 'is_send_pc_friendLinkComplete_mail', '0'],
            [$noAddress, 'is_send_mobile_friendLinkComplete_mail', '1'],
            [$blankMobile, 'mobile_address', 'gone@example.com'],
            [$blankMobile, 'mobile_address', ''],
            [$blankMobile, 'is_send_pc_friendLinkComplete_mail', '0'],
        ] as $i => [$member, $name, $value]) {
            $this->seedConfig($i + 1, $member, $name, $value);
        }

        $this->runUpgrade();

        $rows = DB::table('member_notification_settings')->orderBy('member_id')->get(['member_id', 'kind', 'channel', 'is_enabled'])
            ->map(static fn ($row): array => [$row->member_id, $row->kind, $row->channel, (int) $row->is_enabled])->all();
        $this->assertSame([
            [$this->memberId, 'friend_link_complete', 'mail', 0],
            [$both, 'friend_link_complete', 'mail', 1],
            [$blankPc, 'friend_link_complete', 'mail', 0],
            [$noAddress, 'friend_link_complete', 'mail', 0],
            [$blankMobile, 'friend_link_complete', 'mail', 0],
        ], $rows);
    }

    private function runUpgrade(): void
    {
        DB::statement((new InsertSelectCompiler)->compile(new MemberNotificationSettingUpgrade));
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
