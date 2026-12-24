<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\GroupTalkNotifyMode;
use App\Features\GroupTalk\GroupTalkRoomNotificationRows;
use App\Jobs\BroadcastGroupMessagePosted;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/**
 * Both broadcasts are the real job; the inner one runs whole on a second connection, as another
 * worker would, between the outer one's insert and its replace.
 */
class TalkRoomRowRaceTest extends TestCase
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
        $this->setSnsSetting(SnsSettingKey::GroupTalkNotifyDefault, GroupTalkNotifyMode::All->value);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    /** @return array<string, array{bool}> */
    public static function orders(): array
    {
        return [
            'the newer message lands inside the older one' => [true],
            'the older message lands inside the newer one' => [false],
        ];
    }

    #[DataProvider('orders')]
    public function test_two_broadcasts_racing_for_one_room_leave_the_newer_messages_row(bool $newerInside): void
    {
        $group = Group::factory()->create();
        $author = $this->memberOf($group);
        $reader = $this->memberOf($group);
        $older = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $newer = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        [$outer, $inner] = $newerInside ? [$older, $newer] : [$newer, $older];

        $inserted = 0;
        DB::listen(function (QueryExecuted $query) use (&$inserted, $inner): void {
            if (str_starts_with($query->sql, 'insert into `notifications`') && ++$inserted === 1) {
                $this->onSecondConnection(fn () => $this->broadcast($inner));
            }
        });

        $this->broadcast($outer);

        $this->assertSame(2, $inserted, 'both broadcasts must have written their row');
        $this->assertSame(
            [(int) $newer->getKey()],
            app(GroupTalkRoomNotificationRows::class)
                ->rowsFor((int) $reader->getKey(), (int) $group->getKey())
                ->map(fn (DatabaseNotification $row): int => (int) $row->data['message_id'])
                ->all(),
        );
    }

    public function test_a_broadcast_that_loses_a_deadlock_writes_its_rows_again(): void
    {
        $group = Group::factory()->create();
        $author = $this->memberOf($group);
        $reader = $this->memberOf($group);
        $message = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $inserted = 0;
        DB::listen(function (QueryExecuted $query) use (&$inserted): void {
            if (str_starts_with($query->sql, 'insert into `notifications`') && ++$inserted === 1) {
                throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $this->broadcast($message);

        $this->assertSame(2, $inserted);
        $this->assertCount(1, app(GroupTalkRoomNotificationRows::class)->rowsFor((int) $reader->getKey(), (int) $group->getKey()));
    }

    private function memberOf(Group $group): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    private function broadcast(GroupMessage $message): void
    {
        app()->call([new BroadcastGroupMessagePosted((int) $message->getKey()), 'handle']);
    }
}
