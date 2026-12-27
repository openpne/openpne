<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Upgrade\Runner\FileOwnerPreflight;
use App\Upgrade\Steps\FileUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsSourceActivities;
use Tests\Concerns\SeedsSourceMembers;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/** One owner per file, counted across every owning table FileUpgrade knows. */
class FileOwnerPreflightTest extends UpgradeSqlTestCase
{
    use SeedsSourceActivities, SeedsSourceMembers;

    protected function sourceTables(): array
    {
        return [
            'member',
            ...self::ACTIVITY_SOURCE_TABLES,
            'member_image',
            'diary_image',
            'diary_comment_image',
            'community_topic_image',
            'community_topic_comment_image',
            'community_event_image',
            'community_event_comment_image',
            'message_file',
            'message',
            'message_type',
            'banner_image',
        ];
    }

    public function test_a_file_referenced_from_two_places_is_an_error_and_single_references_are_not(): void
    {
        $member = $this->activeMember();
        $this->seedSourceCommunity(5);
        $this->seedActivity(1, $member->id);
        $this->seedActivity(2, $member->id, ['foreign_table' => 'community', 'foreign_id' => 5]);
        // 40: an activity image and a diary image; 41: a timeline thread's and a talk thread's image;
        // 42 and 43: one reference each.
        $this->seedActivityImage(1, 1, 40);
        DB::table('diary_image')->insert(['id' => 1, 'diary_id' => 9, 'file_id' => 40, 'number' => 1]);
        $this->seedActivityImage(2, 1, 41);
        $this->seedActivityImage(3, 2, 41);
        $this->seedActivityImage(4, 2, 42);
        DB::table('diary_image')->insert(['id' => 2, 'diary_id' => 9, 'file_id' => 43, 'number' => 2]);
        $this->seedReferencedRows();

        $this->assertSame(FileOwnerPreflight::sharedFileOwnerMessage(2, [40, 41]), (new FileOwnerPreflight)->inspect('', null, (new FileUpgrade)->readSourceTables()));

        DB::table('diary_image')->where('id', 1)->delete();
        DB::table('activity_image')->where('id', 3)->delete();
        $this->assertNull((new FileOwnerPreflight)->inspect('', null, (new FileUpgrade)->readSourceTables()));
    }

    public function test_two_references_from_one_row_are_one_owner(): void
    {
        // OpenPNE 3 ActivityDataTable::updateActivity() does not dedupe its images, so one activity can hold one file twice.
        $member = $this->activeMember();
        $this->seedActivity(1, $member->id);
        $this->seedActivityImage(1, 1, 44);
        $this->seedActivityImage(2, 1, 44);
        $this->seedReferencedRows();

        $this->assertNull((new FileOwnerPreflight)->inspect('', null, (new FileUpgrade)->readSourceTables()));
    }

    public function test_an_absent_optional_table_is_left_out_of_the_count(): void
    {
        DB::statement('DROP TABLE `diary_image`');

        $this->assertNull((new FileOwnerPreflight)->inspect('', null, array_values(array_diff((new FileUpgrade)->readSourceTables(), ['diary_image']))));
    }
}
