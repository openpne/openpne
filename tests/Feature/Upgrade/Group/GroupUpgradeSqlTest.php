<?php

namespace Tests\Feature\Upgrade\Group;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Member;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\AdminRequestPreflight;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Runner\Warning;
use App\Upgrade\Steps\GroupCategoryUpgrade;
use App\Upgrade\Steps\GroupJoinRequestUpgrade;
use App\Upgrade\Steps\GroupMemberUpgrade;
use App\Upgrade\Steps\GroupUpgrade;
use App\Upgrade\UpgradeStep;
use App\Upgrade\Verify\UpgradeVerifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class GroupUpgradeSqlTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

    protected function sourceTables(): array
    {
        return [
            'member',
            'file',
            'community_category',
            'community',
            'community_config',
            'community_member',
            'community_member_position',
        ];
    }

    public function test_migrates_communities_categories_members_and_requests(): void
    {
        [$admin, $sub, $member, $applicant] = $this->activeMembers(4);

        // Synthetic root (lft=1, never selectable) + two real children, one admin-only.
        $this->seedCategory(1, 'ROOT', allow: 1, lft: 1);
        $this->seedCategory(2, 'Sports', allow: 1, lft: 2);
        $this->seedCategory(3, 'Staff only', allow: 0, lft: 3);

        // Group 100: closed (approval), described, in a real category.
        $this->seedGroup(100, 'Tokyo Runners', categoryId: 2, createdAt: '2017-08-09 10:11:12');
        $this->seedConfig(100, 'register_policy', 'close');
        $this->seedConfig(100, 'description', 'We run on weekends.');
        // Topic board config: members-only read, admin-only posting.
        $this->seedConfig(100, 'public_flag', 'auth_commu_member');
        $this->seedConfig(100, 'topic_authority', 'admin_only');
        // Marked as a default ("everyone") community (OpenPNE 3 KV value '1').
        $this->seedConfig(100, 'is_default', '1');
        // Admin opted out of join notifications (KV '0' → false).
        $this->seedConfig(100, 'is_send_pc_joinCommunity_mail', '0');
        // Group 101: no config (→ Open default), and points at the dropped root → category nulled.
        $this->seedGroup(101, 'Osaka Cooks', categoryId: 1);

        // Confirmed members of 100 with their position rows; one pending applicant.
        $this->seedGroupMember(1000, 100, $admin->id, isPre: 0);
        $this->seedGroupMember(1001, 100, $sub->id, isPre: 0);
        $this->seedGroupMember(1002, 100, $member->id, isPre: 0);
        $this->seedGroupMember(1003, 100, $applicant->id, isPre: 1);
        $this->seedPosition(1, 100, $admin->id, groupMemberId: 1000, name: 'admin');
        $this->seedPosition(2, 100, $sub->id, groupMemberId: 1001, name: 'sub_admin');
        // A pending admin-transfer target: not a role, lands in groups.pending_admin_member_id.
        $this->seedPosition(3, 100, $member->id, groupMemberId: 1002, name: 'admin_confirm');

        $this->runUpgrade(new GroupCategoryUpgrade);
        $this->runUpgrade(new GroupUpgrade);
        $this->runUpgrade(new GroupMemberUpgrade);
        $this->runUpgrade(new GroupJoinRequestUpgrade);

        // Root dropped; the two real children kept with their creation flag intact.
        $this->assertDatabaseCount('group_categories', 2);
        $this->assertDatabaseMissing('group_categories', ['id' => 1]);
        $this->assertDatabaseHas('group_categories', ['id' => 2, 'name' => 'Sports', 'is_allow_member_group' => 1]);
        $this->assertDatabaseHas('group_categories', ['id' => 3, 'is_allow_member_group' => 0]);

        // Config flattened; pending admin captured; top-image file_id copied verbatim (null here).
        $this->assertDatabaseHas('groups', [
            'id' => 100,
            'name' => 'Tokyo Runners',
            'description' => 'We run on weekends.',
            'register_policy' => JoinPolicy::Approval->value,
            'is_default' => 1,
            'is_join_notification_enabled' => 0,
            'topic_read_access' => TopicReadAccess::MembersOnly->value,
            'topic_post_authority' => TopicPostAuthority::AdminsOnly->value,
            'group_category_id' => 2,
            'pending_admin_member_id' => $member->id,
            'file_id' => null,
            'created_at' => Carbon::parse('2017-08-09 10:11:12'),
        ]);
        // Missing register_policy → Open and missing topic config → the open defaults; reference to
        // the dropped root → null category.
        $this->assertDatabaseHas('groups', [
            'id' => 101,
            'register_policy' => JoinPolicy::Open->value,
            'is_default' => 0,
            'is_join_notification_enabled' => 1,
            'topic_read_access' => TopicReadAccess::Everyone->value,
            'topic_post_authority' => TopicPostAuthority::Members->value,
            'description' => null,
            'group_category_id' => null,
            'pending_admin_member_id' => null,
        ]);

        // Positions folded into role; only confirmed (is_pre=0) members land here.
        $this->assertDatabaseCount('group_members', 3);
        $this->assertDatabaseHas('group_members', ['group_id' => 100, 'member_id' => $admin->id, 'role' => GroupRole::Admin->value]);
        $this->assertDatabaseHas('group_members', ['group_id' => 100, 'member_id' => $sub->id, 'role' => GroupRole::SubAdmin->value]);
        $this->assertDatabaseHas('group_members', ['group_id' => 100, 'member_id' => $member->id, 'role' => GroupRole::Member->value]);

        // The is_pre=1 row is a join request, not a member.
        $this->assertDatabaseCount('group_join_requests', 1);
        $this->assertDatabaseHas('group_join_requests', ['group_id' => 100, 'member_id' => $applicant->id]);
    }

    public function test_a_hand_over_request_an_earlier_admin_made_is_not_carried(): void
    {
        $members = $this->activeMembers(3);
        $id = fn (int $i): int => $members[$i]->id;
        $position = 0;
        $seat = function (int $group, int $member, string $name) use (&$position): void {
            $position++;
            $this->seedGroupMember(1000 + $position, $group, $member, isPre: 0);
            $this->seedPosition($position, $group, $member, groupMemberId: 1000 + $position, name: $name);
        };

        // 200 holds the sitting admin's own request, 201 one made before the sitting admin took office.
        $this->seedGroup(200, 'Current admin', categoryId: null);
        $seat(200, $id(0), 'admin');
        $seat(200, $id(1), 'admin_confirm');
        $this->seedGroup(201, 'Earlier admin', categoryId: null);
        $seat(201, $id(2), 'sub_admin'); // older than the request, so only an admin row can be its yardstick
        $seat(201, $id(1), 'admin_confirm');
        $seat(201, $id(0), 'admin');
        // 202: no admin row, so nothing tells who made it.
        $this->seedGroup(202, 'No admin', categoryId: null);
        $seat(202, $id(1), 'admin_confirm');
        // 203: the latest of two requests predates the admin; the older one is not promoted in its place.
        $this->seedGroup(203, 'Two requests', categoryId: null);
        $seat(203, $id(1), 'admin_confirm');
        $seat(203, $id(2), 'admin_confirm');
        $seat(203, $id(0), 'admin');
        // 204: two admin rows; the request is newer than one of them, which could have made it.
        $this->seedGroup(204, 'Two admins', categoryId: null);
        $seat(204, $id(0), 'admin');
        $seat(204, $id(1), 'admin_confirm');
        $seat(204, $id(2), 'admin');

        $steps = [new GroupCategoryUpgrade, new GroupUpgrade, new GroupMemberUpgrade, new GroupJoinRequestUpgrade];
        $lines = [];
        $out = function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, $steps))->run(new RunOptions, $out), implode("\n", $lines));

        $this->assertSame(
            [200 => $id(1), 201 => null, 202 => $id(1), 203 => null, 204 => $id(1)],
            DB::table('groups')->orderBy('id')->pluck('pending_admin_member_id', 'id')->all(),
        );
        $this->assertContains(
            (new Warning(AdminRequestPreflight::W_EARLIER_ADMIN, AdminRequestPreflight::message(2, [201, 203])))->line(),
            array_map(static fn (string $line): string => preg_replace('/^WARN /', '', $line), $lines),
        );

        $lines = [];
        $this->assertFalse((new UpgradeVerifier(new InsertSelectCompiler, $steps))->verify(new RunOptions, $out)->failed(), implode("\n", $lines));
    }

    public function test_a_membership_or_an_application_held_twice_lands_once(): void
    {
        [$admin, $member, $applicant, $accepted] = $this->activeMembers(4);
        $this->seedGroup(100, 'Tokyo Runners', categoryId: null);
        foreach ([[$member, 0], [$admin, 0], [$admin, 0], [$member, 0], [$applicant, 1], [$applicant, 1], [$accepted, 1], [$accepted, 0]] as $i => [$who, $isPre]) {
            $this->seedGroupMember(1000 + $i, 100, $who->id, isPre: $isPre);
        }
        // OpenPNE 3 wrote the role beside whichever of the two rows it found.
        $this->seedPosition(1, 100, $admin->id, groupMemberId: 1002, name: 'admin');

        $steps = [new GroupCategoryUpgrade, new GroupUpgrade, new GroupMemberUpgrade, new GroupJoinRequestUpgrade];
        $lines = [];
        $out = function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        $this->assertTrue((new UpgradeRunner(new InsertSelectCompiler, $steps))->run(new RunOptions, $out), implode("\n", $lines));

        $this->assertSame(
            [
                1000 => [$member->id, GroupRole::Member->value],
                1001 => [$admin->id, GroupRole::Admin->value],
                1007 => [$accepted->id, GroupRole::Member->value],
            ],
            DB::table('group_members')->orderBy('id')->get()->mapWithKeys(static fn (object $row): array => [$row->id => [$row->member_id, $row->role]])->all(),
        );
        $this->assertSame([$applicant->id], DB::table('group_join_requests')->pluck('member_id')->all());

        $lines = [];
        $this->assertFalse((new UpgradeVerifier(new InsertSelectCompiler, $steps))->verify(new RunOptions, $out)->failed(), implode("\n", $lines));
    }

    public function test_preserves_the_top_image_file_id(): void
    {
        // FileUpgrade keeps file.id, so the community's top-image link resolves; GroupUpgrade
        // carries it onto groups.file_id (FileUpgrade assigns the file its `community` owner).
        DB::table('files')->insert([
            'id' => 42,
            'name' => 'community_top_token',
            'type' => 'image/png',
            'byte_size' => 256,
            'created_at' => '2016-01-01 00:00:00',
            'updated_at' => '2016-01-01 00:00:00',
        ]);
        DB::table('file')->insert(['id' => 42, 'name' => 'top', 'type' => 'image/png', 'created_at' => '2016-02-02 00:00:00', 'updated_at' => '2016-02-02 00:00:00']);
        $this->seedGroup(120, 'Photo Club', categoryId: null, fileId: 42);

        $this->runUpgrade(new GroupUpgrade);

        $this->assertDatabaseHas('groups', ['id' => 120, 'file_id' => 42]);
    }

    public function test_default_community_rows_for_a_member_who_never_activated_are_dropped(): void
    {
        // OpenPNE 3's register form joins the default groups one request before activation, so an
        // abandoned signup leaves a membership row behind for both halves of the is_pre split to drop.
        $joined = $this->activeMember();
        $abandoned = $this->inactiveSourceMember(9100);

        $this->seedCategory(1, 'General', 1, 1);
        $this->seedGroup(100, 'Default', 1);
        $this->seedGroupMember(1000, 100, $joined->id, isPre: 0);
        $this->seedGroupMember(1001, 100, $abandoned, isPre: 0);
        $this->seedGroupMember(1002, 100, $abandoned, isPre: 1);

        $this->runUpgrade(new GroupCategoryUpgrade);
        $this->runUpgrade(new GroupUpgrade);
        $this->runUpgrade(new GroupMemberUpgrade);
        $this->runUpgrade(new GroupJoinRequestUpgrade);

        $this->assertDatabaseCount('group_members', 1);
        $this->assertDatabaseHas('group_members', ['group_id' => 100, 'member_id' => $joined->id]);
        $this->assertDatabaseCount('group_join_requests', 0);
    }

    public function test_categories_keep_the_root_by_root_order_members_picked_from(): void
    {
        // OpenPNE 3's admin numbers each root's children from 0, so a flat sort_order interleaves roots.
        $this->seedCategory(10, 'Hobby', allow: 1, lft: 1, treeKey: 10, sortOrder: 10);
        $this->seedCategory(11, 'Music', allow: 1, lft: 2, treeKey: 10, sortOrder: 0);
        $this->seedCategory(12, 'Books', allow: 1, lft: 4, treeKey: 10, sortOrder: 10);
        $this->seedCategory(20, 'Area', allow: 1, lft: 1, treeKey: 20, sortOrder: 0);
        $this->seedCategory(21, 'Tokyo', allow: 1, lft: 2, treeKey: 20, sortOrder: 10);
        $this->seedCategory(22, 'Osaka', allow: 1, lft: 4, treeKey: 20, sortOrder: 0);
        $this->seedCategory(31, 'Orphan', allow: 1, lft: 2, treeKey: 30, sortOrder: 0);

        $this->runUpgrade(new GroupCategoryUpgrade);

        $this->assertSame(
            [22 => 0, 21 => 10, 11 => 20, 12 => 30, 31 => 40],
            DB::table('group_categories')->orderBy('sort_order')->pluck('sort_order', 'id')->map(fn ($v) => (int) $v)->all(),
        );
    }

    public function test_categories_under_roots_never_sorted_stay_grouped_by_root(): void
    {
        // A site that never used the sort screen has NULL everywhere; one sorted child pins NULL-first.
        $this->seedCategory(10, 'Hobby', allow: 1, lft: 1, treeKey: 10);
        $this->seedCategory(13, 'Music', allow: 1, lft: 2, treeKey: 10);
        $this->seedCategory(11, 'Books', allow: 1, lft: 4, treeKey: 10);
        $this->seedCategory(5, 'Area', allow: 1, lft: 1, treeKey: 5);
        $this->seedCategory(12, 'Tokyo', allow: 1, lft: 2, treeKey: 5);
        $this->seedCategory(14, 'Osaka', allow: 1, lft: 4, treeKey: 5, sortOrder: 0);

        $this->runUpgrade(new GroupCategoryUpgrade);

        $this->assertSame(
            [12 => 0, 14 => 10, 11 => 20, 13 => 30],
            DB::table('group_categories')->orderBy('sort_order')->pluck('sort_order', 'id')->map(fn ($v) => (int) $v)->all(),
        );
    }

    private function runUpgrade(UpgradeStep $step): void
    {
        $this->seedReferencedRows();
        DB::statement((new InsertSelectCompiler)->compile($step));
    }

    private function seedCategory(int $id, string $name, int $allow, int $lft, ?int $treeKey = null, ?int $sortOrder = null): void
    {
        DB::table('community_category')->insert([
            'id' => $id,
            'name' => $name,
            'is_allow_member_community' => $allow,
            'lft' => $lft,
            'tree_key' => $treeKey,
            'sort_order' => $sortOrder,
            'created_at' => '2016-01-01 00:00:00',
            'updated_at' => '2016-01-01 00:00:00',
        ]);
    }

    private function seedGroup(int $id, string $name, ?int $categoryId, ?int $fileId = null, string $createdAt = '2016-02-02 00:00:00'): void
    {
        DB::table('community')->insert([
            'id' => $id,
            'name' => $name,
            'file_id' => $fileId,
            'community_category_id' => $categoryId,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function seedConfig(int $groupId, string $name, string $value): void
    {
        DB::table('community_config')->insert([
            'community_id' => $groupId,
            'name' => $name,
            'value' => $value,
            'created_at' => '2016-02-02 00:00:00',
            'updated_at' => '2016-02-02 00:00:00',
        ]);
    }

    private function seedGroupMember(int $id, int $groupId, int $memberId, int $isPre): void
    {
        DB::table('community_member')->insert([
            'id' => $id,
            'community_id' => $groupId,
            'member_id' => $memberId,
            'is_pre' => $isPre,
            'is_receive_mail_pc' => 0,
            'is_receive_mail_mobile' => 0,
            'created_at' => '2016-03-03 00:00:00',
            'updated_at' => '2016-03-03 00:00:00',
        ]);
    }

    private function seedPosition(int $id, int $groupId, int $memberId, int $groupMemberId, string $name): void
    {
        DB::table('community_member_position')->insert([
            'id' => $id,
            'community_id' => $groupId,
            'member_id' => $memberId,
            'community_member_id' => $groupMemberId,
            'name' => $name,
            'created_at' => '2016-03-03 00:00:00',
            'updated_at' => '2016-03-03 00:00:00',
        ]);
    }
}
