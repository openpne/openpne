<?php

namespace Tests\Feature\Upgrade\DirectMessage;

use App\Models\Member;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\DirectMessageFileUpgrade;
use App\Upgrade\Steps\DirectMessageUpgrade;
use App\Upgrade\UpgradeStep;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

/** The `message_file` step, run after DirectMessageUpgrade has populated the parent messages. */
class DirectMessageFileUpgradeSqlTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['message_file', 'message', 'message_send_list', 'deleted_message', 'message_type'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedType(1, 'message');
        $this->seedType(2, 'friend_link');
        $this->seedType(3, 'community_message');
    }

    public function test_synthesizes_slot_numbers_and_drops_an_attachment_whose_message_is_gone(): void
    {
        $member = Member::factory()->create();
        $this->seedMessage(500, $member->id, messageTypeId: 1); // personal
        $this->seedMessage(501, $member->id, messageTypeId: 2); // friend_link, a letter too
        $this->seedMessage(502, $member->id, messageTypeId: 3); // community_message
        $this->runUpgrade(new DirectMessageUpgrade);

        $this->seedFile(10);
        $this->seedFile(11);
        $this->seedFile(12);
        $this->seedFile(13);
        $this->seedFile(14);
        $this->seedMessageFile(1, 500, 10);
        $this->seedMessageFile(2, 500, 11);
        $this->seedMessageFile(3, 501, 12);
        $this->seedMessageFile(4, 502, 13);
        $this->seedMessageFile(5, 999, 14); // no such message → dropped (the FK could not hold it)

        $this->runUpgrade(new DirectMessageFileUpgrade);

        $this->assertDatabaseCount('direct_message_files', 4);
        $this->assertDatabaseHas('direct_message_files', ['id' => 1, 'direct_message_id' => 500, 'file_id' => 10, 'number' => 1]);
        $this->assertDatabaseHas('direct_message_files', ['id' => 2, 'direct_message_id' => 500, 'file_id' => 11, 'number' => 2]);
        $this->assertDatabaseHas('direct_message_files', ['id' => 3, 'direct_message_id' => 501, 'file_id' => 12, 'number' => 1]);
        $this->assertDatabaseHas('direct_message_files', ['id' => 4, 'direct_message_id' => 502, 'file_id' => 13, 'number' => 1]);
        $this->assertDatabaseMissing('direct_message_files', ['file_id' => 14]);
    }

    private function runUpgrade(UpgradeStep $step): void
    {
        $this->seedReferencedRows();
        DB::statement((new InsertSelectCompiler)->compile($step));
    }

    private function seedFile(int $id): void
    {
        DB::table('files')->insert([
            'id' => $id,
            'name' => "tok_{$id}",
            'type' => 'image/png',
            'byte_size' => 128,
            'created_at' => '2016-01-01 00:00:00',
            'updated_at' => '2016-01-01 00:00:00',
        ]);
    }

    private function seedType(int $id, string $typeName): void
    {
        DB::table('message_type')->insert([
            'id' => $id,
            'type_name' => $typeName,
            'foreign_table' => null,
            'is_deleted' => 0,
            'created_at' => '2016-01-01 00:00:00',
            'updated_at' => '2016-01-01 00:00:00',
        ]);
    }

    private function seedMessage(int $id, int $memberId, int $messageTypeId): void
    {
        DB::table('message')->insert([
            'id' => $id,
            'member_id' => $memberId,
            'subject' => 'Subject',
            'body' => 'Body',
            'is_deleted' => 0,
            'is_send' => 1,
            'thread_message_id' => 0,
            'return_message_id' => 0,
            'message_type_id' => $messageTypeId,
            'foreign_id' => 0,
            'created_at' => '2016-01-01 00:00:00',
            'updated_at' => '2016-01-01 00:00:00',
        ]);
    }

    private function seedMessageFile(int $id, int $messageId, int $fileId): void
    {
        DB::table('message_file')->insert([
            'id' => $id,
            'message_id' => $messageId,
            'file_id' => $fileId,
            'created_at' => '2016-01-01 00:00:00',
            'updated_at' => '2016-01-01 00:00:00',
        ]);
    }
}
