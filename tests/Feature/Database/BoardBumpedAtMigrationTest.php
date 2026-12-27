<?php

namespace Tests\Feature\Database;

use App\Database\StoredTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MigratesFromACopy;
use Tests\TestCase;

/**
 * Runs the board migration against a populated pre-migration schema. No RefreshDatabase: the
 * migration's own DDL is the subject, and a wrapping transaction would hide how the engine treats it.
 */
class BoardBumpedAtMigrationTest extends TestCase
{
    use MigratesFromACopy;

    private const MIGRATION = '2026_09_11_000001_replace_board_activity_key_with_bumped_at';

    /** Comes before the other engines migrate, which takes them seconds. */
    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The rebuild and its sequence are SQLite behaviour; MySQL modifies the column in place.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollBackPastTheBoards();
        DB::table('members')->insert(['id' => 1, 'name' => 'm', 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
        DB::table('groups')->insert(['id' => 1, 'name' => 'g', 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
    }

    /** One story, as each way over the later migrations takes a second: refused, then there, then back. */
    public function test_it_is_refused_whole_backfills_and_rolls_back(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->topic($id, '2018-01-0'.$id.' 09:00:00');
        }
        // By a member whose id is the other topic's, and not in the order of their times.
        DB::table('members')->insert(['id' => 2, 'name' => 'n', 'created_at' => '2018-01-01 00:00:00', 'updated_at' => '2018-01-01 00:00:00']);
        foreach ([1 => '2018-03-01 09:00:00', 2 => '2018-02-01 09:00:00'] as $number => $at) {
            DB::table('group_topic_comments')->insert(['group_topic_id' => 1, 'member_id' => 2, 'number' => $number, 'body' => 'x', 'created_at' => $at, 'updated_at' => $at]);
        }
        DB::table('group_topics')->where('id', 3)->delete();
        DB::table('group_events')->insert(['id' => 1, 'group_id' => 1, 'member_id' => 1, 'name' => 'e', 'body' => 'b', 'open_date' => '2018-02-01 00:00:00', 'open_date_comment' => '', 'area' => '', 'created_at' => null, 'updated_at' => null, 'event_updated_at' => null]);

        // A row without created_at refuses it before any DDL.
        try {
            Artisan::call('migrate', ['--force' => true]);
            $this->fail('the migration ran with an untimed event');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('group_events: 1 row(s) have no created_at', $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('group_topics', 'bumped_at'));
        $this->assertTrue(Schema::hasColumn('group_topics', 'topic_updated_at'));

        // The backfill lands on the last comment, and a deleted id is never reissued.
        DB::table('group_events')->delete();
        Artisan::call('migrate', ['--force' => true]);
        $this->assertSame(['1' => self::inUtc('2018-03-01 09:00:00'), '2' => self::inUtc('2018-01-02 09:00:00')], DB::table('group_topics')->orderBy('id')->pluck('bumped_at', 'id')->all());
        $this->assertSame(4, DB::table('group_topics')->insertGetId(['group_id' => 1, 'member_id' => 1, 'name' => 'n', 'body' => 'b', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'bumped_at' => '2026-01-01 00:00:00']));
        $this->assertSame([['bumped_at', 'id'], ['group_id', 'bumped_at']], array_values(array_filter(array_map(fn (array $i) => $i['columns'], Schema::getIndexes('group_topics')), fn (array $c) => in_array('bumped_at', $c, true))));
        $this->assertFalse(Schema::hasColumn('group_topics', 'topic_updated_at'));

        // The way back folds a later bump into updated_at even when that was null, whether or not a comment made it.
        DB::table('group_topics')->where('id', 1)->update(['bumped_at' => self::inUtc('2026-09-11 09:00:00'), 'updated_at' => null]);
        DB::table('group_topics')->where('id', 2)->update(['bumped_at' => self::inUtc('2026-09-10 09:00:00'), 'updated_at' => null]);
        DB::table('group_topics')->where('id', 4)->update(['bumped_at' => self::inUtc('2026-09-09 09:00:00'), 'updated_at' => self::inUtc('2026-09-12 09:00:00')]);
        $this->rollBackPastTheBoards();
        $this->assertSame([1 => '2026-09-11 09:00:00', 2 => '2026-09-10 09:00:00', 4 => '2026-09-12 09:00:00'], DB::table('group_topics')->orderBy('id')->pluck('updated_at', 'id')->all());
        $this->assertTrue(Schema::hasColumn('group_topics', 'topic_updated_at'));
    }

    private function rollBackPastTheBoards(): void
    {
        $later = DB::table('migrations')->where('migration', '>=', self::MIGRATION)->count();
        Artisan::call('migrate:rollback', ['--force' => true, '--step' => $later]);
        $this->assertFalse(Schema::hasColumn('group_topics', 'bumped_at'));
    }

    /** What a later migration of the same run made of a time on the site's clock. */
    private static function inUtc(string $wall): string
    {
        return StoredTime::format(CarbonImmutable::parse($wall));
    }

    private function topic(int $id, string $createdAt): void
    {
        DB::table('group_topics')->insert(['id' => $id, 'group_id' => 1, 'member_id' => 1, 'name' => 'a', 'body' => 'b', 'created_at' => $createdAt, 'updated_at' => $createdAt, 'topic_updated_at' => null]);
    }
}
