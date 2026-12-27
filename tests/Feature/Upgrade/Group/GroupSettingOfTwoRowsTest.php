<?php

namespace Tests\Feature\Upgrade\Group;

use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Member;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\GroupMemberUpgrade;
use App\Upgrade\Steps\GroupTopicUpgrade;
use App\Upgrade\Steps\GroupUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/**
 * OpenPNE 3 reads a community's setting without an order and saves to the row that query returns:
 * the first one. `community_config` has no unique key on (community_id, name), so a second row of
 * the same name keeps a value OpenPNE 3 never reads again. The upgrade takes the row OpenPNE 3 reads.
 */
class GroupSettingOfTwoRowsTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

    protected function sourceTables(): array
    {
        return ['member', 'file', 'community_category', 'community', 'community_config', 'community_member', 'community_member_position', 'community_topic'];
    }

    public function test_the_row_openpne_3_reads_decides_a_group_with_two_rows_of_one_setting(): void
    {
        [$admin, $stranger] = $this->activeMembers(2);
        $at = ['created_at' => '2016-02-02 00:00:00', 'updated_at' => '2016-02-02 00:00:00'];

        DB::table('community')->insert(['id' => 300, 'name' => 'Private circle'] + $at);
        // Rows 1-3 are the ones OpenPNE 3 reads and its edit form keeps updating.
        foreach ([[1, 'public_flag', 'auth_commu_member'], [2, 'register_policy', 'close'], [3, 'topic_authority', 'admin_only'],
            // Rows 4-6: the twins of a doubled first save, still holding the values of that day.
            [4, 'public_flag', 'public'], [5, 'register_policy', 'open'], [6, 'topic_authority', 'public']] as [$id, $name, $value]) {
            DB::table('community_config')->insert(['id' => $id, 'community_id' => 300, 'name' => $name, 'value' => $value] + $at);
        }
        DB::table('community_member')->insert(['id' => 1, 'community_id' => 300, 'member_id' => $admin->id, 'is_pre' => 0] + $at);
        DB::table('community_member_position')->insert(['id' => 1, 'community_id' => 300, 'member_id' => $admin->id, 'community_member_id' => 1, 'name' => 'admin'] + $at);
        DB::table('community_topic')->insert(['id' => 900, 'community_id' => 300, 'member_id' => $admin->id, 'name' => 'Members only topic', 'body' => 'SECRET-BODY'] + $at);

        // What OpenPNE 3 itself answers for this community (its query, verbatim but for the alias).
        $op3 = fn (string $name) => DB::scalar('SELECT c.value FROM community_config c WHERE (c.name = ? AND c.community_id = ?)', [$name, 300]);
        $this->assertSame('auth_commu_member', $op3('public_flag'));
        $this->assertSame('close', $op3('register_policy'));

        $this->seedReferencedRows();
        foreach ([new GroupUpgrade, new GroupMemberUpgrade, new GroupTopicUpgrade] as $step) {
            DB::statement((new InsertSelectCompiler)->compile($step));
        }

        $group = DB::table('groups')->where('id', 300)->first();
        $leaks = [];
        if ((int) $group->topic_read_access !== TopicReadAccess::MembersOnly->value) {
            $leaks[] = 'topic_read_access='.$group->topic_read_access.' (Everyone)';
        }
        if ((int) $group->register_policy !== JoinPolicy::Approval->value) {
            $leaks[] = 'register_policy='.$group->register_policy.' (Open)';
        }
        if ((int) $group->topic_post_authority !== TopicPostAuthority::AdminsOnly->value) {
            $leaks[] = 'topic_post_authority='.$group->topic_post_authority.' (Members)';
        }

        // Through the site: a member who is not in the group opens the topic.
        $response = $this->actingAs(Member::findOrFail($stranger->id))->get('/topics/900');
        if ($response->status() === 200 && str_contains((string) $response->getContent(), 'SECRET-BODY')) {
            $leaks[] = 'a non-member reads the topic (HTTP 200)';
        }

        $this->assertSame([], $leaks, 'OpenPNE 3 kept this group members-only, by approval, admin-posting; after the upgrade: '.implode('; ', $leaks));
    }

    public function test_any_row_makes_a_default_group_as_openpne_3_joins_new_members_by_any_row(): void
    {
        $at = ['created_at' => '2016-02-02 00:00:00', 'updated_at' => '2016-02-02 00:00:00'];
        foreach ([[301, ['0', '1']], [302, ['1', '0']], [303, ['0', '0']], [304, ['']]] as [$id, $values]) {
            DB::table('community')->insert(['id' => $id, 'name' => 'Group '.$id] + $at);
            foreach ($values as $value) {
                DB::table('community_config')->insert(['community_id' => $id, 'name' => 'is_default', 'value' => $value] + $at);
            }
        }

        $this->seedReferencedRows();
        DB::statement((new InsertSelectCompiler)->compile(new GroupUpgrade));

        $this->assertSame([301 => 1, 302 => 1, 303 => 0, 304 => 0], DB::table('groups')->orderBy('id')->pluck('is_default', 'id')->map(fn ($v) => (int) $v)->all());
    }
}
