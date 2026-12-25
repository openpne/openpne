<?php

namespace Tests\Feature\Upgrade\Member;

use App\Database\StoredTime;
use App\Models\Member;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\MemberUpgrade;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class MemberUpgradeSqlTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['member', 'member_config', 'sns_config'];
    }

    public function test_maps_pc_address_to_email_and_carries_the_md5_password_verbatim(): void
    {
        $md5 = md5('secret');
        $this->seedMember(1, 'Alice');
        $this->seedConfig(1, 'pc_address', 'alice@pc.example');
        $this->seedConfig(1, 'password', $md5);

        $this->runUpgrade();

        // The MD5 must land unchanged — INSERT...SELECT bypasses the model's `hashed` cast.
        $this->assertDatabaseHas('members', [
            'id' => 1,
            'name' => 'Alice',
            'email' => 'alice@pc.example',
            'password' => $md5,
        ]);
    }

    public function test_falls_back_to_the_mobile_address_when_there_is_no_pc_address(): void
    {
        $this->seedMember(2, 'Bob');
        $this->seedConfig(2, 'mobile_address', 'bob@mobile.example');
        $this->seedConfig(2, 'password', md5('x'));

        $this->runUpgrade();

        $this->assertDatabaseHas('members', ['id' => 2, 'email' => 'bob@mobile.example']);
    }

    public function test_pc_address_wins_over_mobile_address(): void
    {
        $this->seedMember(3, 'Carol');
        $this->seedConfig(3, 'pc_address', 'carol@pc.example');
        $this->seedConfig(3, 'mobile_address', 'carol@mobile.example');
        $this->seedConfig(3, 'password', md5('x'));

        $this->runUpgrade();

        $this->assertDatabaseHas('members', ['id' => 3, 'email' => 'carol@pc.example']);
    }

    public function test_member_without_address_or_password_migrates_as_login_impossible(): void
    {
        // An activated member with no usable address: only the unconfirmed `pc_address_pre` exists,
        // plus an empty `pc_address` that NULLIF must collapse to NULL rather than an empty login id.
        $this->seedMember(4, 'Dave');
        $this->seedConfig(4, 'pc_address_pre', 'dave@pre.example');
        $this->seedConfig(4, 'pc_address', '');

        $this->runUpgrade();

        $this->assertDatabaseHas('members', [
            'id' => 4,
            'email' => null,
            'password' => null,
        ]);
    }

    public function test_duplicate_login_email_aborts_the_copy(): void
    {
        // Two members claiming the same address must fail loudly on the unique index rather
        // than silently merge — the operator resolves the collision in the source.
        $this->seedMember(5, 'Eve');
        $this->seedConfig(5, 'pc_address', 'dup@example.com');
        $this->seedConfig(5, 'password', md5('x'));
        $this->seedMember(6, 'Frank');
        $this->seedConfig(6, 'pc_address', 'dup@example.com');
        $this->seedConfig(6, 'password', md5('y'));

        $this->expectException(QueryException::class);
        $this->runUpgrade();
    }

    public function test_maps_profile_page_public_flag_to_profile_visibility(): void
    {
        // member_config[profile_page_public_flag] offered web (4) or members (1); anything else is Members.
        $this->seedMember(10, 'WebPublic');
        $this->seedConfig(10, 'profile_page_public_flag', '4'); // web → Open(0)
        $this->seedMember(11, 'HandEdited');
        $this->seedConfig(11, 'profile_page_public_flag', '2'); // never offered → Members(1)
        $this->seedMember(12, 'NoFlag');                        // unset → Members(1)

        $this->runUpgrade();

        $this->assertSame(0, (int) DB::table('members')->where('id', 10)->value('profile_visibility'));
        $this->assertSame(1, (int) DB::table('members')->where('id', 11)->value('profile_visibility'));
        $this->assertSame(1, (int) DB::table('members')->where('id', 12)->value('profile_visibility'));
    }

    public function test_the_sns_wide_override_is_not_baked_into_the_member_row(): void
    {
        // The override travels as the profile_visibility_policy setting (SnsSettingUpgrade) and is
        // applied on read, so the member's own choice survives it, as member_config did in OpenPNE 3.
        $this->seedSnsConfig('is_allow_config_public_flag_profile_page', '1');
        $this->seedMember(13, 'Chose web');
        $this->seedConfig(13, 'profile_page_public_flag', '4');
        $this->seedMember(14, 'NoFlag');

        $this->runUpgrade();

        $this->assertSame(0, (int) DB::table('members')->where('id', 13)->value('profile_visibility'));
        $this->assertSame(1, (int) DB::table('members')->where('id', 14)->value('profile_visibility'));
    }

    public function test_maps_language_to_a_supported_locale_slug(): void
    {
        $this->seedMember(20, 'Ja');
        $this->seedConfig(20, 'language', 'ja_JP');
        $this->seedMember(21, 'En');
        $this->seedConfig(21, 'language', 'en_US');
        $this->seedMember(22, 'Unknown');
        $this->seedConfig(22, 'language', 'fr_FR'); // unsupported → NULL (request-time chain decides)
        $this->seedMember(23, 'None');              // no language config → NULL

        $this->runUpgrade();

        $this->assertSame('ja', DB::table('members')->where('id', 20)->value('locale'));
        $this->assertSame('en', DB::table('members')->where('id', 21)->value('locale'));
        $this->assertNull(DB::table('members')->where('id', 22)->value('locale'));
        $this->assertNull(DB::table('members')->where('id', 23)->value('locale'));
    }

    public function test_latest_member_config_value_wins_for_a_duplicate(): void
    {
        // member_config has no (member_id, name) unique; the most recent row must win rather
        // than resolving by storage order.
        $this->seedMember(30, 'Dup');
        $this->seedConfigWithId(100, 30, 'pc_address', 'old@example.com');
        $this->seedConfigWithId(200, 30, 'pc_address', 'new@example.com');

        $this->runUpgrade();

        $this->assertDatabaseHas('members', ['id' => 30, 'email' => 'new@example.com']);
    }

    public function test_carries_the_is_login_rejected_ban_flag(): void
    {
        // The admin ban must survive the upgrade so a rejected member stays unable to log in.
        $this->seedMember(40, 'Banned');
        DB::table('member')->where('id', 40)->update(['is_login_rejected' => 1]);
        $this->seedMember(41, 'Allowed'); // seedMember defaults is_login_rejected = 0

        $this->runUpgrade();

        $this->assertSame(1, (int) DB::table('members')->where('id', 40)->value('is_login_rejected'));
        $this->assertSame(0, (int) DB::table('members')->where('id', 41)->value('is_login_rejected'));
    }

    public function test_no_activated_member_row_is_dropped(): void
    {
        $this->seedMember(7, 'Grace');
        $this->seedConfig(7, 'pc_address', 'grace@pc.example');
        $this->seedConfig(7, 'password', md5('x'));
        $this->seedMember(8, 'Heidi'); // no credentials at all

        $this->runUpgrade();

        $this->assertSame(2, Member::query()->count());
    }

    public function test_a_registration_that_never_activated_is_not_a_member(): void
    {
        // OpenPNE 3's opActivateBehavior hides is_active = 0 from every query and isSNSMember() is the
        // same flag, so carrying the row over would publish a member OpenPNE 3 never had.
        $this->seedMember(50, 'Activated');
        $this->seedInactiveMember(51, 'AdminInvitePending');

        $this->runUpgrade();

        $this->assertSame([50], Member::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_an_abandoned_signup_does_not_arrive_with_working_credentials(): void
    {
        // The OpenPNE 3 register form saves nickname, password and address one request before
        // activation, so an abandoned signup is inactive with working credentials OpenPNE 4 would accept.
        $this->seedInactiveMember(52, 'Abandoned');
        $this->seedConfig(52, 'pc_address', 'abandoned@pc.example');
        $this->seedConfig(52, 'password', md5('secret'));

        $this->runUpgrade();

        $this->assertDatabaseMissing('members', ['email' => 'abandoned@pc.example']);
        $this->assertSame(0, Member::query()->count());
    }

    public function test_a_null_activation_flag_reads_as_active(): void
    {
        // OpenPNE 3's listener passes `is_active IS NULL` as well as 1; the column is NOT NULL in the
        // 3.6+ DDL, so a source old enough to hold NULLs is the only way to see it.
        DB::statement('ALTER TABLE `member` MODIFY `is_active` tinyint(1) NULL');
        DB::table('member')->insert([
            'id' => 53, 'name' => 'LegacySchema', 'is_login_rejected' => 0, 'is_active' => null,
            'created_at' => '2018-03-04 12:34:56', 'updated_at' => '2019-06-07 01:02:03',
        ]);

        $this->runUpgrade();

        $this->assertDatabaseHas('members', ['id' => 53, 'name' => 'LegacySchema']);
    }

    private function seedSnsConfig(string $name, string $value): void
    {
        DB::table('sns_config')->insert(['name' => $name, 'value' => $value]);
    }

    public function test_carries_last_login_from_the_typed_value_datetime(): void
    {
        $this->seedMember(30, 'Ivy');
        $this->seedConfig(30, 'lastLogin', '2024-05-06 07:08:09', '2024-05-06 07:08:09');

        $this->runUpgrade();

        $this->assertSame(StoredTime::format(Carbon::parse('2024-05-06 07:08:09')), DB::table('members')->where('id', 30)->value('last_login_at'));
    }

    public function test_a_last_login_with_only_the_text_copy_lands_as_null(): void
    {
        // OpenPNE 3 writes value_datetime and value together; only the typed column is read.
        $this->seedMember(31, 'Jack');
        $this->seedConfig(31, 'lastLogin', '2024-05-06 07:08:09');
        $this->seedMember(32, 'Kim');

        $this->runUpgrade();

        $this->assertNull(DB::table('members')->where('id', 31)->value('last_login_at'));
        $this->assertNull(DB::table('members')->where('id', 32)->value('last_login_at'));
    }

    public function test_the_latest_last_login_row_wins(): void
    {
        $this->seedMember(33, 'Lee');
        $this->seedConfigWithId(901, 33, 'lastLogin', '2024-01-01 00:00:00', '2024-01-01 00:00:00');
        $this->seedConfigWithId(900, 33, 'lastLogin', '2023-01-01 00:00:00', '2023-01-01 00:00:00');

        $this->runUpgrade();

        $this->assertSame(StoredTime::format(Carbon::parse('2024-01-01 00:00:00')), DB::table('members')->where('id', 33)->value('last_login_at'));
    }

    public function test_carries_who_invited_a_member(): void
    {
        // The invited member has the lower id, so the copy must not depend on the inviter's row going first.
        $this->seedMember(60, 'Invited');
        $this->seedMember(61, 'Inviter');
        $this->seedInviter(60, 61);

        $this->runUpgrade();

        $this->assertSame(61, Member::findOrFail(60)->inviter_id);
        $this->assertSame('Inviter', Member::findOrFail(60)->inviter->name);
        $this->assertNull(Member::findOrFail(61)->inviter_id);
    }

    public function test_an_inviter_who_is_not_carried_is_left_out_and_the_member_kept(): void
    {
        $this->seedMember(62, 'InviterWithdrew'); // ON DELETE SET NULL
        $this->seedInactiveMember(63, 'NeverActivated');
        $this->seedMember(64, 'InvitedByInactive');
        $this->seedInviter(64, 63);
        $this->seedMember(65, 'InvitedByMissing');
        Schema::withoutForeignKeyConstraints(fn () => $this->seedInviter(65, 9999));

        $this->runUpgrade();

        $this->assertSame([62 => null, 64 => null, 65 => null], DB::table('members')->orderBy('id')->pluck('inviter_id', 'id')->all());
    }

    private function seedInviter(int $memberId, int $inviterId): void
    {
        DB::table('member')->where('id', $memberId)->update(['invite_member_id' => $inviterId]);
    }

    private function runUpgrade(): void
    {
        DB::statement((new InsertSelectCompiler)->compile(new MemberUpgrade));
    }

    private function seedMember(int $id, string $name): void
    {
        $this->seedMemberRow($id, $name, isActive: 1);
    }

    /** A registration that never completed (MemberTable::createPre, no activate()). */
    private function seedInactiveMember(int $id, string $name): void
    {
        $this->seedMemberRow($id, $name, isActive: 0);
    }

    private function seedMemberRow(int $id, string $name, int $isActive): void
    {
        DB::table('member')->insert([
            'id' => $id,
            'name' => $name,
            'is_login_rejected' => 0,
            'is_active' => $isActive,
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }

    private function seedConfig(int $memberId, string $name, string $value, ?string $valueDatetime = null): void
    {
        DB::table('member_config')->insert([
            'member_id' => $memberId,
            'name' => $name,
            'value' => $value,
            'value_datetime' => $valueDatetime,
            'name_value_hash' => md5($name.$value),
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }

    private function seedConfigWithId(int $id, int $memberId, string $name, string $value, ?string $valueDatetime = null): void
    {
        DB::table('member_config')->insert([
            'id' => $id,
            'member_id' => $memberId,
            'name' => $name,
            'value' => $value,
            'value_datetime' => $valueDatetime,
            'name_value_hash' => md5($name.$value),
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }
}
