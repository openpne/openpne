<?php

namespace Tests\Feature\GroupTalk;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/** The same message sent by two requests at once: the second has looked for the key before the first wrote it. */
class TalkSendKeyRaceTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }
        $this->openSecondConnection();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_the_loser_answers_with_the_message_the_winner_wrote(): void
    {
        $group = Group::factory()->create();
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        $sent = ['body' => 'once', 'send_key' => bin2hex(random_bytes(16))];
        $this->actingAs($member);

        $inner = null;
        $looked = false;
        DB::listen(function (QueryExecuted $query) use (&$inner, &$looked, $group, $sent): void {
            if (! $looked && str_contains($query->sql, 'from `group_message_sends`')) {
                $looked = true;
                $inner = $this->onSecondConnection(fn () => $this->postJson("/groups/{$group->getKey()}/talk", $sent))->assertCreated()->json('id');
            }
        });

        $outer = $this->postJson("/groups/{$group->getKey()}/talk", $sent)->assertSuccessful()->json('id');

        $this->assertNotNull($inner);
        $this->assertSame($inner, $outer);
        $this->assertSame(1, GroupMessage::query()->where('group_id', $group->getKey())->count());
    }
}
