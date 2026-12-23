<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Models\Group;
use App\Models\Member;
use App\Models\UpgradeState;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\FriendPairPreflight;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\SourcePreflight;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\SourceSchema;
use App\Upgrade\Steps\DiaryReactionUpgrade;
use App\Upgrade\Steps\DiaryUpgrade;
use App\Upgrade\Steps\DirectMessageUpgrade;
use App\Upgrade\Steps\FriendshipUpgrade;
use App\Upgrade\Steps\GroupCategoryUpgrade;
use App\Upgrade\Steps\GroupMessageReactionUpgrade;
use App\Upgrade\Steps\GroupMessageUpgrade;
use App\Upgrade\Steps\GroupTopicCommentReactionUpgrade;
use App\Upgrade\Steps\GroupUpgrade;
use App\Upgrade\Steps\MemberNotificationSettingUpgrade;
use App\Upgrade\Steps\MemberPreferenceUpgrade;
use App\Upgrade\Steps\TimelinePostUpgrade;
use App\Upgrade\Steps\TimelineReactionUpgrade;
use App\Upgrade\Steps\TimelineReplyUpgrade;
use App\Upgrade\UpgradeStep;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The preflight's member-reference checks, each pinned as counted over the rows that actually reach
 * a target column, so a deliberately unmigrated row is not an abort. DatabaseMigrations, not
 * MigratesUpgradeTargetsOnce: a run that migrates files rewires the file_bin FK, which mutates the
 * app schema.
 */
class InactiveMemberPreflightTest extends TestCase
{
    use DatabaseMigrations;

    private const SOURCE_TABLES = ['member', 'diary', 'diary_image', 'member_relationship', 'message', 'message_type',
        'message_send_list', 'deleted_message', 'community', 'community_config', 'community_category',
        'community_member', 'community_member_position', 'member_config', 'activity_data', 'activity_image', 'nice',
        'diary_comment', 'community_topic_comment', 'community_event_comment'];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('The preflight introspects information_schema and the runner executes on MySQL.');
        }

        $this->dropSources();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->dropSources();
        }

        parent::tearDown();
    }

    public function test_content_authored_by_a_member_who_never_activated_aborts_before_any_write(): void
    {
        // Stock OpenPNE 3 cannot produce this — an inactive account holds no SNSMember credential —
        // so the upgrade refuses rather than guessing whether to drop the diary and its comments.
        $this->createSources('member', 'diary', 'diary_image');
        $this->seedMember(1, isActive: 0);
        $this->seedDiary(10, memberId: 1);

        [$ok, $output] = $this->runSteps([new DiaryUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('diary.member_id', 1), $output);
        $this->assertDatabaseCount('diaries', 0);
        $this->assertDatabaseCount('openpne4_upgrade_state', 0);
    }

    public function test_content_authored_by_an_activated_member_passes(): void
    {
        $this->createSources('member', 'diary', 'diary_image');
        $this->seedMember(1, isActive: 1);
        Member::factory()->create(['id' => 1]); // MemberUpgrade's output, which diaries.member_id references
        $this->seedDiary(10, memberId: 1);

        [$ok, $output] = $this->runSteps([new DiaryUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertDatabaseCount('diaries', 1);
    }

    public function test_an_activity_is_counted_over_every_landing_not_the_first_steps_filter(): void
    {
        // TimelinePostUpgrade is the first step FROM activity_data and takes only thread starters; a
        // reply by an inactive member reaches a target column through TimelineReplyUpgrade.
        $this->createSources('member', 'activity_data', 'activity_image', 'community');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        Member::factory()->create(['id' => 1]);
        $this->seedActivity(10, memberId: 1);
        $this->seedActivity(11, memberId: 2, replyTo: 10);
        $this->seedActivity(12, memberId: 2, foreignTable: 'diary'); // not migrated, so not an abort

        [$ok, $output] = $this->runSteps([new TimelinePostUpgrade, new TimelineReplyUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('activity_data.member_id', 1), $output);

        DB::table('activity_data')->where('id', 11)->delete();
        [$ok, $output] = $this->runSteps([new TimelinePostUpgrade, new TimelineReplyUpgrade]);

        $this->assertTrue($ok, $output);
    }

    public function test_a_like_by_an_inactive_member_aborts_only_where_its_activity_is_migrated(): void
    {
        $this->createSources('member', 'activity_data', 'activity_image', 'community', 'nice');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        Member::factory()->create(['id' => 1]);
        $this->seedActivity(10, memberId: 1);
        $this->seedActivity(11, memberId: 1, foreignTable: 'diary'); // not migrated
        $this->seedNice(20, memberId: 2, foreignId: 11);
        $steps = [new TimelinePostUpgrade, new TimelineReactionUpgrade];

        [$ok, $output] = $this->runSteps($steps);
        $this->assertTrue($ok, $output);
        $this->assertStringNotContainsString('nice.member_id', $output);

        $this->seedNice(21, memberId: 2, foreignId: 10);
        [$ok, $output] = $this->runSteps($steps, new RunOptions(forceRestart: true));

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('nice.member_id', 1), $output);

        // The group landing counts too, not only the first reaction step's own filter.
        DB::table('nice')->where('id', 21)->delete();
        DB::table('community')->insert(['id' => 1, 'name' => 'C', 'file_id' => null, 'community_category_id' => null, 'created_at' => '2015-01-01 00:00:00', 'updated_at' => '2015-01-01 00:00:00']);
        Group::factory()->create(['id' => 1]);
        $this->seedActivity(12, memberId: 1, foreignTable: 'community');
        $this->seedNice(22, memberId: 2, foreignId: 12);
        [$ok, $output] = $this->runSteps([...$steps, new GroupMessageUpgrade, new GroupMessageReactionUpgrade], new RunOptions(forceRestart: true));

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('nice.member_id', 1), $output);
    }

    /** The like names opDiaryPlugin's table from opLikePlugin's row: without the plugin the branch is skipped, with it the like is counted. */
    public function test_a_like_by_an_inactive_member_on_a_diary_aborts_only_where_the_diary_plugin_is_installed(): void
    {
        $this->createSources('member', 'activity_data', 'activity_image', 'community', 'nice');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        Member::factory()->create(['id' => 1]);
        $this->seedActivity(10, memberId: 1);
        DB::table('nice')->insert(['id' => 30, 'member_id' => 2, 'foreign_table' => 'D', 'foreign_id' => 1,
            'foreign_hash' => md5('D,1'), 'created_at' => '2016-01-01 00:00:00', 'updated_at' => '2016-01-01 00:00:00']);
        $steps = [new TimelinePostUpgrade, new TimelineReactionUpgrade, new DiaryReactionUpgrade];

        [$ok, $output] = $this->runSteps($steps, new RunOptions(dryRun: true));
        $this->assertTrue($ok, $output);
        [$ok, $output] = $this->runSteps($steps);
        $this->assertTrue($ok, $output);
        $this->assertStringNotContainsString('nice.member_id', $output);

        // Both tables the like scope names, or the plugin group reads as partial.
        $this->createSources('diary', 'diary_comment');
        $this->seedDiary(1, memberId: 1);
        [$ok, $output] = $this->runSteps([...$steps, new DiaryUpgrade], new RunOptions(forceRestart: true));

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('nice.member_id', 1), $output);
    }

    public function test_a_like_by_an_inactive_member_on_a_topic_comment_aborts_only_where_the_board_plugin_is_installed(): void
    {
        $this->createSources('member', 'activity_data', 'activity_image', 'community', 'nice');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        Member::factory()->create(['id' => 1]);
        $this->seedActivity(10, memberId: 1);
        DB::table('nice')->insert(['id' => 31, 'member_id' => 2, 'foreign_table' => 't', 'foreign_id' => 1,
            'foreign_hash' => md5('t,1'), 'created_at' => '2016-01-01 00:00:00', 'updated_at' => '2016-01-01 00:00:00']);
        $steps = [new TimelinePostUpgrade, new TimelineReactionUpgrade, new GroupTopicCommentReactionUpgrade];

        [$ok, $output] = $this->runSteps($steps);
        $this->assertTrue($ok, $output);

        // Both board comment tables the like scope names, or the plugin group reads as partial.
        $this->createSources('community_topic_comment', 'community_event_comment');
        DB::table('community_topic_comment')->insert(['id' => 1, 'community_topic_id' => 1, 'member_id' => 1, 'number' => 1, 'body' => 'B',
            'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
        [$ok, $output] = $this->runSteps($steps, new RunOptions(forceRestart: true));

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('nice.member_id', 1), $output);
    }

    public function test_a_personal_message_from_an_inactive_sender_still_aborts(): void
    {
        $this->createSources('member', 'message', 'message_type', 'message_send_list', 'deleted_message');
        $this->seedMember(1, isActive: 0);
        $this->seedMessageType(1, 'message');
        $this->seedMessage(10, memberId: 1, typeId: 1);

        [$ok, $output] = $this->runSteps([new DirectMessageUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('message.member_id', 1), $output);
    }

    public function test_a_request_letter_from_an_inactive_sender_aborts_like_a_personal_one(): void
    {
        // Every message type migrates, so none is out of the count's scope.
        $this->createSources('member', 'message', 'message_type', 'message_send_list', 'deleted_message');
        $this->seedMember(1, isActive: 0);
        $this->seedMessageType(2, 'friend_link');
        $this->seedMessage(10, memberId: 1, typeId: 2);

        [$ok, $output] = $this->runSteps([new DirectMessageUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('message.member_id', 1), $output);
    }

    public function test_a_send_list_row_is_counted_through_its_parent_message_not_the_from_step_filter(): void
    {
        // A draft's recipient reaches direct_messages.draft_recipient_id by correlated subquery, so the
        // sent-only filter of DirectMessageRecipientUpgrade is the wrong set to count over.
        $this->createSources('member', 'message', 'message_type', 'message_send_list', 'deleted_message');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        $this->seedMessageType(1, 'message');
        $this->seedMessage(10, memberId: 1, typeId: 1, isSend: 0); // a draft
        DB::table('message_send_list')->insert(['id' => 1, 'message_id' => 10, 'member_id' => 2, 'is_read' => 0,
            'is_deleted' => 0, 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);

        [$ok, $output] = $this->runSteps([new DirectMessageUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('message_send_list.member_id', 1), $output);
    }

    public function test_an_inactive_recipient_of_a_request_letter_aborts(): void
    {
        // The scope and DirectMessageRecipientUpgrade's filter must cover the same rows whatever the type.
        $this->createSources('member', 'message', 'message_type', 'message_send_list', 'deleted_message');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        $this->seedMessageType(2, 'friend_link');
        $this->seedMessage(10, memberId: 1, typeId: 2);
        $this->seedSendListRow(1, messageId: 10, memberId: 2);

        [$ok, $output] = $this->runSteps([new DirectMessageUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('message_send_list.member_id', 1), $output);
    }

    public function test_only_the_position_row_that_becomes_a_target_column_is_counted(): void
    {
        // community_member_position feeds groups.pending_admin_member_id from its admin_confirm
        // row alone; the other names are read for the community role, which carries no member id.
        $this->createGroupSources();
        $this->seedMember(1, isActive: 0);
        $this->seedGroup(100);
        $this->seedPosition(1, groupId: 100, memberId: 1, name: 'sub_admin_confirm');

        [$ok, $output] = $this->runSteps([new GroupCategoryUpgrade, new GroupUpgrade]);

        $this->assertTrue($ok, $output);

        $this->seedPosition(2, groupId: 100, memberId: 1, name: 'admin_confirm');
        // The first run completed the site; the preflight is read again only on a site still open.
        UpgradeState::query()->where('step_key', UpgradeRunner::RUN_KEY)->delete();

        [$ok, $output] = $this->runSteps([new GroupCategoryUpgrade, new GroupUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(
            SourcePreflight::inactiveMemberReferenceMessage('community_member_position.member_id', 1),
            $output,
        );
    }

    public function test_a_draft_send_list_row_the_step_discards_is_not_an_abort(): void
    {
        // Only the lowest-id send-list row is folded onto draft_recipient_id, so refusing over a
        // discarded duplicate would contradict the step.
        $this->createSources('member', 'message', 'message_type', 'message_send_list', 'deleted_message');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        $this->seedMessageType(1, 'message');
        $this->seedMessage(10, memberId: 1, typeId: 1, isSend: 0);
        $this->seedSendListRow(1, messageId: 10, memberId: 1); // selected (lowest id), activated
        $this->seedSendListRow(2, messageId: 10, memberId: 2); // discarded duplicate, inactive
        Member::factory()->create(['id' => 1]); // MemberUpgrade's output, which the message references

        [$ok, $output] = $this->runSteps([new DirectMessageUpgrade]);

        $this->assertTrue($ok, $output);
    }

    public function test_the_draft_send_list_row_the_step_reads_is_an_abort(): void
    {
        $this->createSources('member', 'message', 'message_type', 'message_send_list', 'deleted_message');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        $this->seedMessageType(1, 'message');
        $this->seedMessage(10, memberId: 1, typeId: 1, isSend: 0);
        $this->seedSendListRow(1, messageId: 10, memberId: 2); // selected, inactive
        $this->seedSendListRow(2, messageId: 10, memberId: 1);

        [$ok, $output] = $this->runSteps([new DirectMessageUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::inactiveMemberReferenceMessage('message_send_list.member_id', 1), $output);
    }

    public function test_a_send_list_row_under_an_out_of_range_is_send_is_not_an_abort(): void
    {
        // is_send is a bare tinyint with no CHECK, and a third value puts no member id anywhere (folded
        // only at 0, receipts only at 1), so the row migrates as a recipient-less draft without a refusal.
        $this->createSources('member', 'message', 'message_type', 'message_send_list', 'deleted_message');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        Member::factory()->create(['id' => 1]);
        $this->seedMessageType(1, 'message');
        $this->seedMessage(10, memberId: 1, typeId: 1, isSend: 2);
        $this->seedSendListRow(1, messageId: 10, memberId: 2); // would be the selected row, inactive

        [$ok, $output] = $this->runSteps([new DirectMessageUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertDatabaseHas('direct_messages', ['id' => 10, 'draft_recipient_id' => null]);
    }

    public function test_a_superseded_admin_confirm_row_is_not_an_abort(): void
    {
        // (community_member_id, name) is the UNIQUE, so a community can hold several admin_confirm
        // rows and GroupUpgrade reads only the latest.
        $this->createGroupSources();
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        $this->seedGroup(100);
        $this->seedPosition(1, groupId: 100, memberId: 2, name: 'admin_confirm'); // superseded, inactive
        $this->seedPosition(2, groupId: 100, memberId: 1, name: 'admin_confirm'); // latest, activated
        Member::factory()->create(['id' => 1]); // MemberUpgrade's output, which pending_admin_member_id references

        [$ok, $output] = $this->runSteps([new GroupCategoryUpgrade, new GroupUpgrade]);

        $this->assertTrue($ok, $output);
    }

    public function test_an_admin_confirm_row_an_earlier_admin_made_is_not_an_abort(): void
    {
        // The step drops this request, so refusing over its inactive member would contradict the step.
        $this->createGroupSources();
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        $this->seedGroup(100);
        $this->seedPosition(1, groupId: 100, memberId: 2, name: 'admin_confirm');
        $this->seedPosition(2, groupId: 100, memberId: 1, name: 'admin');

        [$ok, $output] = $this->runSteps([new GroupCategoryUpgrade, new GroupUpgrade]);

        $this->assertTrue($ok, $output);
    }

    public function test_the_latest_admin_confirm_row_is_an_abort(): void
    {
        $this->createGroupSources();
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        $this->seedGroup(100);
        $this->seedPosition(1, groupId: 100, memberId: 1, name: 'admin_confirm');
        $this->seedPosition(2, groupId: 100, memberId: 2, name: 'admin_confirm'); // latest, inactive

        [$ok, $output] = $this->runSteps([new GroupCategoryUpgrade, new GroupUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(
            SourcePreflight::inactiveMemberReferenceMessage('community_member_position.member_id', 1),
            $output,
        );
    }

    public function test_a_refuse_only_subset_still_verifies_the_columns_its_check_reads(): void
    {
        // No step in this subset selects FROM `member`, so only the refusal count reaches is_active;
        // it must abort with the column message rather than throw inside the count.
        $this->createSources('member', 'diary', 'diary_image');
        DB::statement('ALTER TABLE `member` DROP COLUMN `is_active`');

        [$ok, $output] = $this->runSteps([new DiaryUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingColumnMessage('member', 'is_active'), $output);
    }

    public function test_a_subquery_only_refuse_table_verifies_the_columns_its_scope_reads(): void
    {
        // community_member_position is no step's FROM, so neither its member_id nor the `name` the
        // scope narrows by is attributed to any step's consumed columns.
        $this->createGroupSources();
        DB::statement('ALTER TABLE `community_member_position` DROP COLUMN `name`');

        [$ok, $output] = $this->runSteps([new GroupCategoryUpgrade, new GroupUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(SourcePreflight::missingColumnMessage('community_member_position', 'name'), $output);
    }

    public function test_dangling_rows_are_counted_across_every_step_reading_the_column(): void
    {
        // member_config is guarded by both the preference and the notification-settings steps with
        // different name filters, so counting one step's slice would under-report the total.
        $this->createSources('member', 'member_config');
        $this->seedConfig(1, memberId: 999, name: 'diary_public_flag');              // MemberPreferenceUpgrade
        $this->seedConfig(2, memberId: 999, name: 'is_send_pc_diaryReplyPost_mail'); // MemberNotificationSettingUpgrade

        [$ok, $output] = $this->runSteps([new MemberPreferenceUpgrade, new MemberNotificationSettingUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(
            SourcePreflight::danglingMemberReferenceMessage('member_config.member_id', 2),
            $output,
        );
    }

    public function test_a_guarded_tables_inactive_reference_is_dropped_not_refused(): void
    {
        // The registration artifacts are the expected case: the guard drops them and the run proceeds.
        $this->createSources('member', 'member_relationship');
        $this->seedMember(1, isActive: 1);
        $this->seedMember(2, isActive: 0);
        $this->seedRelationship(1, 2);

        [$ok, $output] = $this->runSteps([new FriendshipUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertDatabaseCount('friendships', 0);
    }

    public function test_a_guarded_reference_to_a_member_missing_from_the_source_aborts(): void
    {
        // The guard would swallow this as "not activated"; an absent member is a broken dump, so it
        // gets its own refusal rather than vanishing into the drop.
        $this->createSources('member', 'member_relationship');
        $this->seedMember(1, isActive: 1);
        $this->seedRelationship(1, 999); // no member 999
        $this->seedRelationship(999, 1);

        [$ok, $output] = $this->runSteps([new FriendshipUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString(
            SourcePreflight::danglingMemberReferenceMessage('member_relationship.member_id_to', 1),
            $output,
        );
        $this->assertDatabaseCount('friendships', 0);
    }

    public function test_half_a_friendship_with_a_member_missing_from_the_source_is_warned_of(): void
    {
        $this->createSources('member', 'member_relationship');
        $this->seedMember(1, isActive: 1);
        $this->seedRelationship(1, 999); // no member 999

        [$ok, $output] = $this->runSteps([new FriendshipUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertStringContainsString('W-FRIEND-ONE-WAY: '.FriendPairPreflight::message(1, ['1→999']), $output);
        $this->assertDatabaseCount('friendships', 0);
    }

    private function createGroupSources(): void
    {
        $this->createSources('member', 'community', 'community_config', 'community_category',
            'community_member', 'community_member_position');
    }

    private function seedSendListRow(int $id, int $messageId, int $memberId): void
    {
        DB::table('message_send_list')->insert(['id' => $id, 'message_id' => $messageId, 'member_id' => $memberId,
            'is_read' => 0, 'is_deleted' => 0, 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
    }

    private function seedConfig(int $id, int $memberId, string $name): void
    {
        DB::table('member_config')->insert(['id' => $id, 'member_id' => $memberId, 'name' => $name, 'value' => '1',
            'name_value_hash' => md5($name.'1'), 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
    }

    private function createSources(string ...$tables): void
    {
        foreach ($tables as $table) {
            DB::statement(SourceSchema::default()->createStatement($table, withoutForeignKeys: true));
        }
    }

    private function dropSources(): void
    {
        foreach (array_reverse(self::SOURCE_TABLES) as $table) {
            DB::statement("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    private function seedMember(int $id, int $isActive): void
    {
        DB::table('member')->insert(['id' => $id, 'name' => "Member {$id}", 'is_login_rejected' => 0,
            'is_active' => $isActive, 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
    }

    private function seedActivity(int $id, int $memberId, ?int $replyTo = null, ?string $foreignTable = null): void
    {
        DB::table('activity_data')->insert([
            'id' => $id, 'member_id' => $memberId, 'in_reply_to_activity_id' => $replyTo, 'body' => 'b', 'uri' => null, 'public_flag' => 1,
            'is_pc' => 1, 'is_mobile' => 1, 'source' => null, 'source_uri' => null, 'foreign_table' => $foreignTable, 'foreign_id' => $foreignTable === null ? null : 1,
            'template' => null, 'template_param' => null, 'created_at' => '2016-01-01 00:00:00', 'updated_at' => '2016-01-01 00:00:00',
        ]);
    }

    private function seedNice(int $id, int $memberId, int $foreignId): void
    {
        DB::table('nice')->insert(['id' => $id, 'member_id' => $memberId, 'foreign_table' => 'A', 'foreign_id' => $foreignId,
            'foreign_hash' => md5("A,{$foreignId}"), 'created_at' => '2016-01-01 00:00:00', 'updated_at' => '2016-01-01 00:00:00']);
    }

    private function seedDiary(int $id, int $memberId): void
    {
        DB::table('diary')->insert(['id' => $id, 'member_id' => $memberId, 'title' => 'T', 'body' => 'B',
            'public_flag' => 1, 'is_open' => 1, 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
    }

    private function seedMessageType(int $id, string $name): void
    {
        DB::table('message_type')->insert(['id' => $id, 'type_name' => $name, 'is_deleted' => 0,
            'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
    }

    private function seedMessage(int $id, int $memberId, int $typeId, int $isSend = 1): void
    {
        DB::table('message')->insert(['id' => $id, 'member_id' => $memberId, 'message_type_id' => $typeId,
            'subject' => 'S', 'body' => 'B', 'foreign_id' => 0, 'return_message_id' => 0, 'thread_message_id' => 0,
            'is_send' => $isSend, 'is_deleted' => 0,
            'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
    }

    private function seedGroup(int $id): void
    {
        DB::table('community')->insert(['id' => $id, 'name' => 'C', 'created_at' => '2018-01-01 00:00:00',
            'updated_at' => '2018-01-01 00:00:00']);
    }

    private function seedPosition(int $id, int $groupId, int $memberId, string $name): void
    {
        DB::table('community_member_position')->insert(['id' => $id, 'community_id' => $groupId,
            'member_id' => $memberId, 'community_member_id' => $id, 'name' => $name,
            'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
    }

    private function seedRelationship(int $from, int $to): void
    {
        DB::table('member_relationship')->insert(['member_id_from' => $from, 'member_id_to' => $to,
            'is_friend' => 1, 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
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
}
