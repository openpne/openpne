<?php

namespace Tests\Feature\Upgrade\GroupEvent;

use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\GroupEventUpgrade;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class GroupEventUpgradeSqlTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['community_event'];
    }

    public function test_preserves_id_community_author_scheduling_and_timestamps(): void
    {
        $group = Group::factory()->create();
        $author = Member::factory()->create();
        $this->seedSourceEvent(555, $group->getKey(), $author->getKey(), [
            'name' => 'Morning run',
            'body' => 'Meet at the gate.',
            'open_date' => '2020-05-06 00:00:00',
            'open_date_comment' => '07:00 start',
            'area' => 'Yoyogi Park',
            'application_deadline' => '2020-05-05 00:00:00',
            'capacity' => 12,
            'event_updated_at' => '2020-04-01 09:08:07',
        ]);

        $this->runUpgrade();

        // id, content, the scheduling fields and the post dates come from the source row, not the
        // upgrade run's clock; bumped_at is the created_at placeholder until BoardBumpBackfill runs.
        $this->assertDatabaseHas('group_events', [
            'id' => 555,
            'group_id' => $group->getKey(),
            'member_id' => $author->getKey(),
            'name' => 'Morning run',
            'body' => 'Meet at the gate.',
            'open_date' => '2020-05-06 00:00:00',
            'open_time' => null,
            'open_date_comment' => '07:00 start',
            'area' => 'Yoyogi Park',
            'application_deadline' => '2020-05-05 00:00:00',
            'capacity' => 12,
            'bumped_at' => Carbon::parse('2018-03-04 12:34:56'),
            'edited_at' => null,
            'created_at' => Carbon::parse('2018-03-04 12:34:56'),
            'updated_at' => Carbon::parse('2019-06-07 01:02:03'),
        ]);
    }

    public function test_keeps_event_of_a_withdrawn_author_with_null_member(): void
    {
        // OpenPNE 3 sets member_id NULL when the author withdraws but keeps the event.
        $group = Group::factory()->create();
        $this->seedSourceEvent(1, $group->getKey(), null);

        $this->runUpgrade();

        $this->assertNull(GroupEvent::findOrFail(1)->member_id);
    }

    public function test_carries_null_optional_scheduling_fields(): void
    {
        // application_deadline and capacity are nullable; an open event without a deadline / cap
        // must import with those columns NULL, and a null event_updated_at maps nowhere.
        $group = Group::factory()->create();
        $this->seedSourceEvent(1, $group->getKey(), null, [
            'application_deadline' => null,
            'capacity' => null,
            'event_updated_at' => null,
        ]);

        $this->runUpgrade();

        $event = GroupEvent::findOrFail(1);
        $this->assertNull($event->application_deadline);
        $this->assertNull($event->capacity);
        $this->assertTrue($event->bumped_at->equalTo('2018-03-04 12:34:56'));
    }

    public function test_preserves_long_text_fields(): void
    {
        // name/body/open_date_comment/area are TEXT in OpenPNE 3; >255-char values must not truncate.
        $group = Group::factory()->create();
        $longBody = str_repeat('本文', 5000);
        $longArea = str_repeat('場', 500);
        $this->seedSourceEvent(1, $group->getKey(), null, ['body' => $longBody, 'area' => $longArea]);

        $this->runUpgrade();

        $event = GroupEvent::findOrFail(1);
        $this->assertSame($longBody, $event->body);
        $this->assertSame($longArea, $event->area);
    }

    private function runUpgrade(): void
    {
        $this->seedReferencedRows();
        DB::statement((new InsertSelectCompiler)->compile(new GroupEventUpgrade));
    }

    private function seedSourceEvent(int $id, int $groupId, ?int $memberId, array $overrides = []): void
    {
        DB::table('community_event')->insert(array_merge([
            'id' => $id,
            'community_id' => $groupId,
            'member_id' => $memberId,
            'name' => 'Legacy event',
            'body' => 'Legacy body',
            'event_updated_at' => '2019-06-07 01:02:03',
            'open_date' => '2019-07-01 00:00:00',
            'open_date_comment' => '18:00-',
            'area' => 'Shibuya',
            'application_deadline' => '2019-06-30 00:00:00',
            'capacity' => 20,
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ], $overrides));
    }
}
