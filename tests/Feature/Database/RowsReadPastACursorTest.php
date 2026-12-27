<?php

namespace Tests\Feature\Database;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\Queries\NavTalkRooms;
use App\Features\Timeline\Queries\FriendFeed;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Reads that start at a cursor, held to a number of rows and not to a plan: MySQL and MariaDB answered the same
 * from everything newer than it (docs/internals/ordering.md, "The index of a deep page").
 */
class RowsReadPastACursorTest extends TestCase
{
    use RefreshDatabase;

    private const int ROWS = 600;

    public function test_a_page_far_back_in_a_talk_does_not_read_what_is_newer(): void
    {
        [$group] = $this->longTalk();
        $old = GroupMessage::query()->orderBy('created_at')->offset(100)->firstOrFail();
        $talk = app(GroupTalkMessages::class);

        $this->assertLessThan(self::ROWS / 2, $this->rowsRead(fn () => $talk->before($group, GroupTalkCursor::of($old))));
        $this->assertLessThan(self::ROWS / 2, $this->rowsRead(fn () => $talk->around($group, GroupTalkCursor::of($old))));
    }

    public function test_the_sidebar_stops_counting_where_its_pill_does(): void
    {
        [, $viewer] = $this->longTalk();

        $read = $this->rowsRead(fn () => app(NavTalkRooms::class)($viewer));

        $this->assertLessThan(self::ROWS / 2, $read);
    }

    public function test_a_page_far_back_in_the_friends_feed_does_not_read_what_is_newer(): void
    {
        [$viewer, $friend] = Member::factory()->count(2)->create()->all();
        DB::table('friendships')->insert([
            ['member_id' => $viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $viewer->getKey(), 'created_at' => now()],
        ]);
        DB::table('timeline_posts')->insert($this->minutes(fn (string $at): array => [
            'member_id' => $friend->getKey(), 'body' => 'x', 'visibility' => Visibility::Members->value, 'created_at' => $at, 'updated_at' => $at,
        ]));
        $id = (int) DB::table('timeline_posts')->orderBy('created_at')->offset(30)->value('id');
        $cursor = new StreamCursor(Carbon::parse('2026-01-01 00:30:00')->toImmutable(), $id);

        $read = $this->rowsRead(fn () => app(FriendFeed::class)($viewer, $cursor));

        $this->assertLessThan(self::ROWS / 2, $read);
    }

    /** @return array{Group, Member} a member who has read nothing of it */
    private function longTalk(): array
    {
        $group = Group::factory()->create();
        [$viewer, $author] = Member::factory()->count(2)->create()->all();
        DB::table('group_members')->insert(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey(), 'talk_read_at' => '2025-01-01 00:00:00', 'talk_read_message_id' => 0]);
        DB::table('group_messages')->insert($this->minutes(fn (string $at): array => [
            'group_id' => $group->getKey(), 'member_id' => $author->getKey(), 'body' => 'x', 'created_at' => $at, 'updated_at' => $at,
        ]));

        return [$group, $viewer];
    }

    /**
     * @param  Closure(string): array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function minutes(Closure $row): array
    {
        return array_map(fn (int $i): array => $row(Carbon::parse('2026-01-01')->addMinutes($i)->format('Y-m-d H:i:s')), range(0, self::ROWS - 1));
    }

    /** @param  Closure(): mixed  $read */
    private function rowsRead(Closure $read): int
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite does not say how many rows it read.');
        }
        $handler = fn (): int => (int) collect(DB::select("show session status like 'Handler_read%'"))->sum('Value');
        $start = $handler();
        $read();

        return $handler() - $start;
    }
}
