<?php

namespace Tests\Feature\Upgrade\Profile;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Steps\MemberProfileUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class MemberProfileUpgradePlanTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['member', 'profile', 'profile_option', 'profile_option_translation', 'member_profile'];
    }

    /** At this size MySQL 8.4 walks the `lft` index for a bare `lft` order, and a `profile_id`-only lookup is a `ref` that still reads every member's rows of the field. */
    public function test_no_correlated_subquery_reads_beyond_the_members_rows(): void
    {
        $members = 50;
        $this->seedSource($members);
        DB::statement('ANALYZE TABLE `member`, `profile`, `profile_option`, `profile_option_translation`, `member_profile`');

        // Named, as MySQL 9.7 answers a bare EXPLAIN with a tree.
        $plan = collect(DB::select('EXPLAIN FORMAT=TRADITIONAL '.(new InsertSelectCompiler)->compileSelect(new MemberProfileUpgrade)))
            ->map(fn (object $row): array => array_change_key_case((array) $row));
        $wide = $plan
            ->filter(fn (array $row): bool => $row['select_type'] !== 'PRIMARY'
                && (in_array($row['type'], ['ALL', 'index'], true) || $row['rows'] >= $members))
            ->map(fn (array $row): string => "{$row['id']} {$row['table']} {$row['type']} ".($row['key'] ?? '-')." rows={$row['rows']}");

        $this->assertNotEmpty($plan->where('select_type', 'DEPENDENT SUBQUERY'));
        $this->assertSame([], $wide->values()->all());
    }

    /** Per member: ten single-value fields, a birthday, and a custom date with its year/month/day children (MemberProfileTable::createChild()). */
    private function seedSource(int $members): void
    {
        $now = '2019-01-01 00:00:00';
        $profiles = [];
        foreach (range(1, 12) as $id) {
            $profiles[] = [
                'id' => $id,
                'name' => match ($id) {
                    11 => 'custom_date', 12 => 'op_preset_birthday', default => "custom_{$id}"
                },
                'form_type' => $id >= 11 ? 'date' : 'input',
                'value_type' => 'string',
                'default_public_flag' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('profile')->insert($profiles);
        DB::table('profile_option')->insert(array_map(
            fn (int $i): array => ['id' => 110 + $i, 'profile_id' => 11, 'sort_order' => $i, 'created_at' => $now, 'updated_at' => $now],
            [0, 1, 2],
        ));
        DB::table('profile_option_translation')->insert(array_map(
            fn (int $id): array => ['id' => $id, 'lang' => 'ja_JP', 'value' => "option {$id}"],
            [110, 111, 112],
        ));

        $row = fn (int $id, int $member, int $profile, array $tree): array => $tree + [
            'id' => $id,
            'member_id' => $member,
            'profile_id' => $profile,
            'profile_option_id' => null,
            'value' => 'v',
            'value_datetime' => null,
            'public_flag' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        foreach (range(1, $members) as $m) {
            DB::table('member')->insert(['id' => $m, 'name' => "m{$m}", 'is_login_rejected' => 0, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $rows = [];
            foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 12] as $p) {
                $id = $p * 1000 + $m;
                $rows[] = $row($id, $m, $p, ['tree_key' => $id, 'lft' => 1, 'rgt' => 2, 'level' => 0]);
            }
            $root = 11000 + $m;
            $rows[] = $row($root, $m, 11, ['tree_key' => $root, 'lft' => 1, 'rgt' => 8, 'level' => 0]);
            foreach (['1990', '5', '5'] as $i => $part) {
                $rows[] = ['value' => $part, 'profile_option_id' => 110 + $i, 'public_flag' => null]
                    + $row((13 + $i) * 1000 + $m, $m, 11, ['tree_key' => $root, 'lft' => 2 + 2 * $i, 'rgt' => 3 + 2 * $i, 'level' => 1]);
            }
            DB::table('member_profile')->insert($rows);
        }
    }
}
