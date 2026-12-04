<?php

namespace App\Features\Profile\Actions;

use App\Models\ProfileOption;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * No authorization: the admin panel's delete. A member's last row on the option stays as the field's
 * row with no value when it carries a visibility the member could choose (docs/internals/member-profile.md, "Storage model").
 */
class DeleteProfileOption
{
    private const CHUNK = 1000;

    public function __invoke(ProfileOption $option): void
    {
        $connection = DB::connection();
        // MariaDB's `innodb_snapshot_isolation` refuses the rewrite of a row a save replaced after the read, which keepVisibilities() means to match nothing.
        $isolation = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
            ? $connection->selectOne("SHOW SESSION VARIABLES WHERE Variable_name = 'innodb_snapshot_isolation'", [], false)?->Value
            : null;

        try {
            if ($isolation === 'ON') {
                $connection->statement('SET SESSION innodb_snapshot_isolation = OFF');
            }
            $this->delete($option);
        } finally {
            if ($isolation === 'ON') {
                $connection->statement('SET SESSION innodb_snapshot_isolation = ON');
            }
        }
    }

    /** Retried on the concurrency errors Laravel retries: a save choosing the option again can deadlock with the option lock. */
    private function delete(ProfileOption $option): void
    {
        DB::transaction(function () use ($option): void {
            // InnoDB checks a new row's foreign key under a shared lock on this row, so a save choosing the option waits here.
            $locked = ProfileOption::query()->whereKey($option->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            if ($locked->profile?->is_edit_public_flag) {
                $this->keepVisibilities((int) $locked->getKey(), (int) $locked->profile_id);
            }

            $locked->delete();
        }, attempts: 3);
    }

    /**
     * The rows are read from the snapshot taken under the option lock and rewritten by id: a save that
     * committed since replaced its member's rows, so a replaced row's id matches nothing.
     */
    private function keepVisibilities(int $optionId, int $profileId): void
    {
        // On a small table MySQL and MariaDB plan a long list of ids as a scan of the whole primary key, which locks every row until commit.
        $table = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? DB::raw('`member_profiles` force index (primary)') : 'member_profiles';
        $after = 0;
        do {
            $ids = DB::table('member_profiles as last')
                ->where('last.profile_option_id', $optionId)
                ->where('last.profile_id', $profileId)
                ->whereNotNull('last.visibility')
                ->where('last.id', '>', $after)
                ->whereNotExists(fn (Builder $other) => $other->from('member_profiles as other')
                    ->whereColumn('other.member_id', 'last.member_id')
                    ->whereColumn('other.profile_id', 'last.profile_id')
                    ->where(fn (Builder $kept) => $kept->whereNull('other.profile_option_id')
                        ->orWhere('other.profile_option_id', '<>', $optionId)
                        ->orWhereColumn('other.id', '<', 'last.id')))
                ->orderBy('last.id')
                ->limit(self::CHUNK)
                ->pluck('last.id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            if ($ids === []) {
                break;
            }

            DB::table($table)->whereIntegerInRaw('id', $ids)->update(['profile_option_id' => null, 'value' => null, 'value_datetime' => null, 'updated_at' => now()]);
            $after = end($ids);
        } while (count($ids) === self::CHUNK);
    }
}
