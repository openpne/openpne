<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** RefreshDatabase is required: the SQLite lane is in-memory, and an unmigrated schema would pass vacuously. */
class TimeAxisIndexesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_site_wide_posting_time_list_has_its_axis_index(): void
    {
        foreach (['diaries', 'members', 'groups', 'group_messages'] as $table) {
            $this->assertContains(['created_at', 'id'], $this->indexColumns($table), $table);
        }
    }

    public function test_the_boards_carry_a_posting_time_axis_and_the_events_a_date_axis(): void
    {
        foreach (['group_topics', 'group_events'] as $table) {
            $this->assertContains(['created_at', 'id'], $this->indexColumns($table), $table);
            $this->assertContains(['group_id', 'created_at', 'id'], $this->indexColumns($table), $table);
        }
        $this->assertContains(['open_date', 'id'], $this->indexColumns('group_events'));
    }

    public function test_the_timeline_axes_carry_the_reply_flag_and_nothing_else_leads_with_it(): void
    {
        $columns = $this->indexColumns('timeline_posts');

        $this->assertContains(['in_reply_to_id', 'created_at', 'id'], $columns);
        $this->assertSame(1, count(array_keys(array_column($columns, 0), 'in_reply_to_id', true)), 'indexes leading with in_reply_to_id');
        $this->assertNotContains(['created_at', 'id'], $columns);
        $this->assertNotContains(['member_id', 'created_at'], $columns);
    }

    public function test_the_member_scoped_axes_keep_their_index(): void
    {
        $this->assertContains(['member_id', 'created_at'], $this->indexColumns('diaries'));
        $this->assertContains(['member_id', 'in_reply_to_id', 'created_at'], $this->indexColumns('timeline_posts'));
        $this->assertContains(['group_id', 'created_at', 'id', 'member_id'], $this->indexColumns('group_messages'));
        $this->assertNotContains(['group_id', 'created_at', 'id'], $this->indexColumns('group_messages'));
    }

    public function test_no_index_leads_with_the_unused_thread_id(): void
    {
        $this->assertNotContains('thread_id', array_column($this->indexColumns('direct_messages'), 0));
        $this->assertContains(['sender_id', 'is_draft', 'sender_deleted_at'], $this->indexColumns('direct_messages'));
        $this->assertContains(['sender_id', 'is_draft', 'created_at', 'id'], $this->indexColumns('direct_messages'));
        $this->assertContains(['recipient_id', 'recipient_deleted_at'], $this->indexColumns('direct_message_recipients'));
    }

    public function test_unread_messages_are_counted_without_reading_the_whole_mailbox(): void
    {
        $this->assertContains(['recipient_id', 'read_at', 'recipient_deleted_at', 'recipient_purged_at'], $this->indexColumns('direct_message_recipients'));
    }

    public function test_the_birthdays_are_read_from_an_index_alone(): void
    {
        $this->assertContains(['profile_id', 'value_datetime', 'visibility', 'member_id'], $this->indexColumns('member_profiles'));
    }

    public function test_what_every_list_counts_is_in_an_index(): void
    {
        $this->assertContains(['reactable_type', 'reactable_id', 'emoji', 'created_at', 'member_id'], $this->indexColumns('reactions'));
        $this->assertContains(['diary_id', 'created_at', 'member_id'], $this->indexColumns('diary_comments'));
    }

    public function test_a_search_by_birthday_asks_sqlite_for_one_member_at_a_time(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('About the plan SQLite makes without statistics.');
        }

        foreach (["strftime('%m-%d', p.value_datetime) >= '03-01'", "p.value_datetime <= '2006-01-01'"] as $birthday) {
            $plan = implode("\n", array_column(DB::select('EXPLAIN QUERY PLAN SELECT count(*) FROM members m WHERE EXISTS '
                ."(SELECT 1 FROM member_profiles p WHERE p.member_id = m.id AND p.profile_id = 1 AND {$birthday} AND coalesce(p.visibility, 1) <= 1)"), 'detail'));

            $this->assertStringContainsString('(member_id=? AND profile_id=?', $plan);
        }
    }

    /** @return list<list<string>> */
    private function indexColumns(string $table): array
    {
        return array_values(array_map(fn (array $index) => $index['columns'], Schema::getIndexes($table)));
    }
}
