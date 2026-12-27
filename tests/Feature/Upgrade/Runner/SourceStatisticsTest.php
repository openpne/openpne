<?php

namespace Tests\Feature\Upgrade\Runner;

use App\Upgrade\Runner\SourceStatistics;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class SourceStatisticsTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['member_config', 'member'];
    }

    public function test_a_full_table_counted_as_empty_is_recounted(): void
    {
        // As right after a restore, when the background recount has not come yet.
        DB::statement('ALTER TABLE `member_config` STATS_AUTO_RECALC = 0');
        DB::select('ANALYZE TABLE `member_config`');
        $this->assertSame([], (new SourceStatistics)->refresh('', null, ['member_config', 'member']));

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (range(1, 1500) as $i) {
            $rows[] = ['id' => $i, 'member_id' => $i, 'name' => 'n', 'value' => 'v', 'name_value_hash' => '', 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00'];
        }
        DB::table('member_config')->insert($rows);
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        DB::statement('ALTER TABLE `member_config` COMMENT = "makes the server read the stored count again"');
        $estimate = fn (): int => (int) ((array) DB::selectOne('explain format=traditional select * from `member_config`'))['rows'];
        $this->assertLessThan(100, $estimate());

        $this->assertSame(['member_config'], (new SourceStatistics)->refresh('', null, ['member_config', 'member']));
        $this->assertGreaterThan(1000, $estimate());
    }
}
