<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Models\Member;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Notifications\Friend\FriendRequestedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SqliteBindLimit;
use Tests\TestCase;

class ConsumeNotificationRowsTest extends TestCase
{
    use RefreshDatabase;
    use SqliteBindLimit;

    public function test_marks_more_rows_read_than_one_update_could_bind(): void
    {
        $member = Member::factory()->create();
        $ids = array_map(fn (): string => (string) Str::uuid(), range(1, 1000));
        foreach (array_chunk($ids, 100) as $part) {
            DB::table('notifications')->insert(array_map(fn (string $id): array => [
                'id' => $id,
                'type' => 'test',
                'notifiable_type' => $member->getMorphClass(),
                'notifiable_id' => $member->getKey(),
                'data' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ], $part));
        }

        $this->withinSqliteBindLimit(fn () => app(ConsumeNotificationRows::class)->markRead(...$ids));

        $this->assertSame(0, DatabaseNotification::query()->whereNull('read_at')->count());
    }

    public function test_a_target_spends_its_own_rows_and_not_those_whose_number_contains_its_id(): void
    {
        $member = Member::factory()->create();
        $this->diaryRow($member, 12);
        $this->diaryRow($member, 12, ['diary_comment_id' => 7]);
        $this->diaryRow($member, 123);
        $this->diaryRow($member, 5, ['diary_comment_id' => 12]);
        $this->diaryRow(Member::factory()->create(), 12);

        app(ConsumeNotificationRows::class)->markTargetsRead($member->getKey(), NotificationTarget::diary(12));

        $this->assertSame([5, 12, 123], $this->unreadDiaries());
    }

    public function test_more_targets_than_are_looked_for_in_sql_spend_theirs_and_no_others(): void
    {
        $member = Member::factory()->create();
        foreach (range(1, 80) as $diary) {
            $this->diaryRow($member, $diary);
        }

        app(ConsumeNotificationRows::class)->markTargetsRead($member->getKey(), ...array_map(NotificationTarget::diary(...), range(1, 78)));

        $this->assertSame([79, 80], $this->unreadDiaries());
    }

    public function test_a_target_holding_more_rows_than_one_read_takes_is_spent_whole(): void
    {
        $member = Member::factory()->create();
        foreach (range(1, 1100) as $comment) {
            $this->diaryRow($member, 3, ['diary_comment_id' => $comment]);
        }

        $this->withinSqliteBindLimit(
            fn () => app(ConsumeNotificationRows::class)->markTargetsRead($member->getKey(), NotificationTarget::diary(3)),
        );

        $this->assertSame([], $this->unreadDiaries());
    }

    public function test_a_page_of_the_readers_own_spends_its_rows_beside_a_target_with_an_id(): void
    {
        $member = Member::factory()->create();
        $this->row($member, FriendRequestedNotification::class, ['kind' => 'friend_requested', 'requester_id' => 9]);
        $this->diaryRow($member, 4);
        $this->diaryRow($member, 6);

        app(ConsumeNotificationRows::class)->markTargetsRead($member->getKey(), NotificationTarget::friendRequests(), NotificationTarget::diary(4));

        $this->assertSame([6], $this->unreadDiaries());
        $this->assertSame(1, DatabaseNotification::query()->whereNull('read_at')->count());
    }

    /** @param  array<string, mixed>  $data */
    private function diaryRow(Member $member, int $diary, array $data = []): void
    {
        $this->row($member, DiaryPostedNotification::class, ['kind' => 'diary_posted', 'diary_id' => $diary] + $data);
    }

    /** @param  array<string, mixed>  $data */
    private function row(Member $member, string $type, array $data): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => $type,
            'notifiable_type' => $member->getMorphClass(),
            'notifiable_id' => $member->getKey(),
            'data' => json_encode($data),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return list<int> */
    private function unreadDiaries(): array
    {
        return DatabaseNotification::query()->whereNull('read_at')->get()
            ->map(fn (DatabaseNotification $row): ?int => $row->data['diary_id'] ?? null)
            ->filter()->sort()->values()->all();
    }
}
