<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Features\Group\JoinPolicy;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\FileOwnerPreflight;
use App\Upgrade\Runner\LeftPluginPreflight;
use App\Upgrade\Runner\OrphanRowPreflight;
use App\Upgrade\Runner\RunOptions;
use App\Upgrade\Runner\SourcePreflight;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\SourceSchema;
use App\Upgrade\Steps\DiaryCommentImageUpgrade;
use App\Upgrade\Steps\DiaryCommentUpgrade;
use App\Upgrade\Steps\DiaryImageUpgrade;
use App\Upgrade\Steps\DirectMessageRecipientUpgrade;
use App\Upgrade\Steps\DirectMessageUpgrade;
use App\Upgrade\Steps\FileUpgrade;
use App\Upgrade\Steps\GroupCategoryUpgrade;
use App\Upgrade\Steps\GroupEventCommentUpgrade;
use App\Upgrade\Steps\GroupEventUpgrade;
use App\Upgrade\Steps\GroupMemberUpgrade;
use App\Upgrade\Steps\GroupTopicCommentUpgrade;
use App\Upgrade\Steps\GroupTopicImageUpgrade;
use App\Upgrade\Steps\GroupTopicUpgrade;
use App\Upgrade\Steps\GroupUpgrade;
use App\Upgrade\Steps\MemberUpgrade;
use App\Upgrade\UpgradeStep;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/** What a site converted from OpenPNE 2, or one with tables an old plugin made without foreign keys, holds and stock OpenPNE 3 does not. */
class IncompleteSourceTest extends UpgradeSqlTestCase
{
    use SeedsSourceMembers;

    private const GONE = 9999;

    private const AT = ['created_at' => '2008-04-01 10:00:00', 'updated_at' => '2008-04-01 10:00:00'];

    protected function sourceTables(): array
    {
        return ['member', 'member_config', 'file', 'diary', 'diary_comment', 'diary_image', 'diary_comment_image',
            'community_category', 'community', 'community_config', 'community_member', 'community_member_position',
            'community_topic', 'community_topic_comment', 'community_topic_image', 'community_topic_comment_image',
            'community_event', 'community_event_comment', 'community_event_member', 'community_event_image', 'community_event_comment_image',
            'activity_data', 'activity_image', 'banner_image', 'member_image',
            'message', 'message_file', 'message_send_list', 'deleted_message'];
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            DB::statement('DROP TABLE IF EXISTS `album`, `album_image`, `favorite`');
        }

        parent::tearDown();
    }

    public function test_what_a_member_the_source_does_not_hold_wrote_is_carried_without_an_author(): void
    {
        $author = $this->activeMember();
        $this->seedGroup(1);
        $this->insert('diary', ['id' => 1, 'member_id' => $author->id, 'title' => 't', 'body' => 'b']);
        Diary::factory()->create(['id' => 1]);
        $this->insert('diary_comment', ['id' => 10, 'diary_id' => 1, 'member_id' => self::GONE, 'number' => 1, 'body' => 'b']);
        $this->insert('diary_comment', ['id' => 11, 'diary_id' => 1, 'member_id' => $author->id, 'number' => 2, 'body' => 'b']);
        $this->insert('community_topic', ['id' => 20, 'community_id' => 1, 'member_id' => self::GONE, 'name' => 'n', 'body' => 'b']);
        $this->insert('community_topic_comment', ['id' => 21, 'community_topic_id' => 20, 'member_id' => self::GONE, 'number' => 1, 'body' => 'b']);
        $this->insert('community_event', ['id' => 30, 'community_id' => 1, 'member_id' => self::GONE, 'name' => 'n', 'body' => 'b', 'open_date' => '2008-05-01', 'open_date_comment' => '', 'area' => '']);
        $this->insert('community_event_comment', ['id' => 31, 'community_event_id' => 30, 'member_id' => self::GONE, 'number' => 1, 'body' => 'b']);
        $this->insert('message', ['id' => 40, 'member_id' => self::GONE, 'subject' => 's', 'body' => 'b', 'is_send' => 1]);
        $this->insert('message_send_list', ['id' => 41, 'message_id' => 40, 'member_id' => self::GONE]);
        $this->insert('message', ['id' => 42, 'member_id' => $author->id, 'subject' => 's', 'body' => 'b', 'is_send' => 0]);
        $this->insert('message_send_list', ['id' => 43, 'message_id' => 42, 'member_id' => self::GONE]);

        [$ok, $output] = $this->runSteps([new DiaryCommentUpgrade, new GroupTopicUpgrade, new GroupTopicCommentUpgrade, new GroupEventUpgrade,
            new GroupEventCommentUpgrade, new DirectMessageUpgrade, new DirectMessageRecipientUpgrade]);

        $this->assertTrue($ok, $output);
        foreach (['diary_comments' => 10, 'group_topics' => 20, 'group_topic_comments' => 21, 'group_events' => 30, 'group_event_comments' => 31] as $table => $id) {
            $this->assertDatabaseHas($table, ['id' => $id, 'member_id' => null]);
        }
        $this->assertDatabaseHas('diary_comments', ['id' => 11, 'member_id' => $author->id]);
        $this->assertDatabaseHas('direct_messages', ['id' => 40, 'sender_id' => null]);
        $this->assertDatabaseHas('direct_message_recipients', ['id' => 41, 'recipient_id' => null]);
        $this->assertDatabaseHas('direct_messages', ['id' => 42, 'sender_id' => $author->id, 'draft_recipient_id' => null]);
        foreach (['diary_comment.member_id' => 1, 'community_topic.member_id' => 1, 'community_topic_comment.member_id' => 1, 'community_event.member_id' => 1,
            'community_event_comment.member_id' => 1, 'message.member_id' => 1, 'message_send_list.member_id' => 2] as $reference => $rows) {
            $this->assertStringContainsString('WARN '.SourcePreflight::W_AUTHOR_MISSING.': '.SourcePreflight::authorMissingMessage($reference, $rows), $output);
        }
    }

    public function test_a_comment_by_a_member_who_never_activated_is_still_refused(): void
    {
        $this->insert('diary', ['id' => 1, 'member_id' => 1, 'title' => 't', 'body' => 'b']);
        Diary::factory()->create(['id' => 1]);
        $this->insert('diary_comment', ['id' => 10, 'diary_id' => 1, 'member_id' => $this->inactiveSourceMember(900), 'number' => 1, 'body' => 'b']);
        $this->insert('diary_comment', ['id' => 11, 'diary_id' => 1, 'member_id' => self::GONE, 'number' => 2, 'body' => 'b']);

        [$ok, $output] = $this->runSteps([new DiaryCommentUpgrade]);

        $this->assertFalse($ok);
        $this->assertStringContainsString('ERROR '.SourcePreflight::inactiveMemberReferenceMessage('diary_comment.member_id', 1), $output);
        $this->assertDatabaseCount('diary_comments', 0);
    }

    public function test_a_row_whose_parent_is_gone_is_left_behind_and_counted(): void
    {
        $author = $this->activeMember();
        $this->insert('diary', ['id' => 1, 'member_id' => $author->id, 'title' => 't', 'body' => 'b']);
        Diary::factory()->create(['id' => 1]);
        $this->insert('file', ['id' => 5, 'name' => 'tok', 'type' => 'image/png']);
        DB::table('files')->insert(['id' => 5, 'name' => 'tok', 'type' => 'image/png', 'byte_size' => 1] + self::AT);
        $this->insert('diary_comment', ['id' => 10, 'diary_id' => 1, 'member_id' => $author->id, 'number' => 1, 'body' => 'b']);
        $this->insert('diary_comment', ['id' => 11, 'diary_id' => self::GONE, 'member_id' => $author->id, 'number' => 1, 'body' => 'b']);
        DB::table('diary_image')->insert([
            ['id' => 20, 'diary_id' => 1, 'file_id' => 5, 'number' => 1],
            ['id' => 21, 'diary_id' => 1, 'file_id' => 0, 'number' => 2],
            ['id' => 22, 'diary_id' => self::GONE, 'file_id' => 5, 'number' => 1],
        ]);
        DB::table('diary_comment_image')->insert([
            ['id' => 30, 'diary_comment_id' => 10, 'file_id' => 5],
            // Its comment is there, but goes with its own diary.
            ['id' => 31, 'diary_comment_id' => 11, 'file_id' => 5],
        ]);
        $steps = [new DiaryCommentUpgrade, new DiaryImageUpgrade, new DiaryCommentImageUpgrade];

        [$ok, $output] = $this->runSteps($steps);

        $this->assertTrue($ok, $output);
        $this->assertSame([10], DiaryComment::pluck('id')->all());
        $this->assertSame([20], DB::table('diary_images')->pluck('id')->all());
        $this->assertSame([30], DB::table('diary_comment_images')->pluck('id')->all());
        foreach (['diary_comment' => [1, [11]], 'diary_image' => [2, [21, 22]], 'diary_comment_image' => [1, [31]]] as $table => [$rows, $ids]) {
            $this->assertStringContainsString('WARN '.OrphanRowPreflight::W_ORPHAN_ROW.': '.OrphanRowPreflight::message($table, $rows, $ids), $output);
        }
    }

    public function test_a_row_left_behind_neither_owns_its_file_nor_stops_the_run(): void
    {
        $author = $this->activeMember();
        $this->insert('diary', ['id' => 1, 'member_id' => $author->id, 'title' => 't', 'body' => 'b']);
        foreach ([5, 6] as $id) {
            $this->insert('file', ['id' => $id, 'name' => "f{$id}", 'type' => 'image/png']);
        }
        DB::table('diary_image')->insert([
            // File 5 is the picture of diary 1; the row of the missing diary names it too. File 6 is only the missing diary's.
            ['id' => 20, 'diary_id' => self::GONE, 'file_id' => 5, 'number' => 1],
            ['id' => 21, 'diary_id' => 1, 'file_id' => 5, 'number' => 1],
            ['id' => 22, 'diary_id' => self::GONE, 'file_id' => 6, 'number' => 2],
            // Two rows and no file: nothing is shared.
            ['id' => 23, 'diary_id' => 1, 'file_id' => 0, 'number' => 2],
            ['id' => 24, 'diary_id' => 2, 'file_id' => 0, 'number' => 1],
        ]);
        $this->insert('community_member', ['id' => 1, 'community_id' => self::GONE, 'member_id' => self::GONE]);
        $tables = $this->sourceTables();

        $this->assertNull((new FileOwnerPreflight)->inspect('', null, $tables));
        $steps = [new DiaryImageUpgrade, new GroupMemberUpgrade];
        $this->assertSame([], (new SourcePreflight($steps, SourceSchema::default()))->inactiveMemberReferences('', null)['dangling']);

        $owners = DB::select((new InsertSelectCompiler)->compileQuery(new FileUpgrade, '`file`.`id` AS `id`, '
            .(new FileUpgrade)->columns()['related_entity_type']->selectSql().' AS `type`, '.(new FileUpgrade)->columns()['related_entity_id']->selectSql().' AS `owner`'));
        $this->assertEquals([(object) ['id' => 5, 'type' => 'diary', 'owner' => 1], (object) ['id' => 6, 'type' => null, 'owner' => null]], $owners);
    }

    /** An image slot OpenPNE 3 left empty is no orphan: the step's own filter drops it. */
    public function test_a_whole_source_reports_no_orphans(): void
    {
        $author = $this->activeMember();
        $this->seedGroup(1);
        $this->insert('community_topic', ['id' => 20, 'community_id' => 1, 'member_id' => $author->id, 'name' => 'n', 'body' => 'b']);
        DB::table('community_topic_image')->insert(['id' => 1, 'post_id' => 20, 'file_id' => null, 'number' => 1]);

        [$ok, $output] = $this->runSteps([new GroupTopicUpgrade, new GroupTopicImageUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertStringNotContainsString(OrphanRowPreflight::W_ORPHAN_ROW, $output);
        $this->assertStringNotContainsString(SourcePreflight::W_AUTHOR_MISSING, $output);
        $this->assertSame(1, GroupTopic::count());
    }

    public function test_a_zero_date_that_means_none_arrives_as_null(): void
    {
        $this->seedSourceMember(1, isActive: 1);
        $this->seedGroup(1);
        $this->withSqlMode('', function (): void {
            DB::table('member_config')->insert(['member_id' => 1, 'name' => 'lastLogin', 'value' => '0000-00-00 00:00:00', 'value_datetime' => '0000-00-00 00:00:00', 'name_value_hash' => '', ...self::AT]);
            DB::table('community_category')->insert(['id' => 7, 'name' => 'c', 'lft' => 2, 'created_at' => '0000-00-00 00:00:00', 'updated_at' => '0000-00-00 00:00:00']);
            DB::table('community_event')->insert(['id' => 30, 'community_id' => 1, 'member_id' => null, 'name' => 'n', 'body' => 'b', 'open_date' => '2008-05-01', 'open_date_comment' => '', 'area' => '', 'application_deadline' => '0000-00-00 00:00:00', ...self::AT]);
        });

        [$ok, $output] = $this->runSteps([new MemberUpgrade, new GroupCategoryUpgrade, new GroupEventUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertDatabaseHas('members', ['id' => 1, 'last_login_at' => null]);
        $this->assertDatabaseHas('group_categories', ['id' => 7, 'created_at' => null, 'updated_at' => null]);
        $this->assertDatabaseHas('group_events', ['id' => 30, 'application_deadline' => null]);
    }

    /** OpenPNE 2's converter wrote the name OpenPNE 3 corrected in 3.5, after which it no longer read the row and let everyone in. */
    public function test_a_group_that_asked_for_approval_in_openpne_2_still_does(): void
    {
        foreach ([1 => ['register_poricy' => 'close'], 2 => ['register_poricy' => 'close', 'register_policy' => 'open'], 3 => ['register_poricy' => 'open'], 4 => []] as $id => $config) {
            $this->insert('community', ['id' => $id, 'name' => "g{$id}"]);
            foreach ($config as $name => $value) {
                $this->insert('community_config', ['community_id' => $id, 'name' => $name, 'value' => $value]);
            }
        }

        [$ok, $output] = $this->runSteps([new GroupUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertSame([1 => JoinPolicy::Approval, 2 => JoinPolicy::Open, 3 => JoinPolicy::Open, 4 => JoinPolicy::Open], Group::orderBy('id')->get()->pluck('register_policy', 'id')->all());
        $this->assertStringNotContainsString(SourcePreflight::W_UNKNOWN_NAME, $output);
    }

    public function test_a_group_whose_picture_is_gone_arrives_without_one(): void
    {
        $this->insert('community', ['id' => 1, 'name' => 'g', 'file_id' => 77]);

        [$ok, $output] = $this->runSteps([new GroupUpgrade]);

        $this->assertTrue($ok, $output);
        $this->assertDatabaseHas('groups', ['id' => 1, 'file_id' => null]);
    }

    public function test_the_tables_of_a_plugin_with_no_counterpart_are_named(): void
    {
        DB::statement('CREATE TABLE `album` (`id` int PRIMARY KEY, `public_flag` int)');
        DB::statement('CREATE TABLE `album_image` (`id` int PRIMARY KEY, `album_id` int)');
        // Another program's table of the same name.
        DB::statement('CREATE TABLE `favorite` (`id` int PRIMARY KEY, `url` text)');
        DB::table('album')->insert(['id' => 1]);
        DB::table('album_image')->insert([['id' => 1], ['id' => 2]]);
        DB::table('favorite')->insert(['id' => 1]);

        $warnings = (new LeftPluginPreflight)->inspect('', null)->warnings;

        $this->assertCount(1, $warnings);
        $this->assertSame(3, $warnings[0]->count);
        $this->assertSame(LeftPluginPreflight::message('opAlbumPlugin', ['album' => 1, 'album_image' => 2]), $warnings[0]->message);
        $this->assertStringContainsString('openpne:prune-ownerless-files', $warnings[0]->message);
    }

    private function seedGroup(int $id): void
    {
        $this->insert('community', ['id' => $id, 'name' => 'g']);
        Group::factory()->create(['id' => $id]);
    }

    /** @param  array<string, mixed>  $row */
    private function insert(string $table, array $row): void
    {
        DB::table($table)->insert($row + self::AT);
    }

    /**
     * @param  list<UpgradeStep>  $steps
     * @return array{bool, string}
     */
    private function runSteps(array $steps): array
    {
        $lines = [];
        $ok = (new UpgradeRunner(new InsertSelectCompiler, $steps))->run(new RunOptions, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        return [$ok, implode("\n", $lines)];
    }
}
