<?php

namespace App\Features\Profile\Actions;

use App\Features\Profile\Queries\FieldRows;
use App\Models\ProfileOption;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * No authorization: the admin panel's delete. A member's row on the option stays, with no value, where
 * the field's audience would go with it: as the last row, when it carries a visibility the member could
 * choose, or as the first of several that differ (docs/internals/member-profile.md, "Storage model").
 */
class DeleteProfileOption
{
    private const CHUNK = 1000;

    /** Retried on the concurrency errors Laravel retries: a save choosing the option again can deadlock with the option lock. */
    public function __invoke(ProfileOption $option): void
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
            $ids = DB::table('member_profiles')
                ->where('profile_option_id', $optionId)
                ->where('profile_id', $profileId)
                ->where('id', '>', $after)
                ->tap(FieldRows::firstOnly(...))
                ->where(fn (Builder $row) => $row
                    ->where(fn (Builder $last) => $last->whereNotNull('visibility')->whereNotExists($this->staying($optionId)))
                    ->orWhereExists(fn (Builder $other) => $this->staying($optionId)($other
                        ->whereRaw('COALESCE(other.visibility, -1) <> COALESCE(member_profiles.visibility, -1)'))))
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            if ($ids === []) {
                break;
            }

            DB::table($table)->whereIntegerInRaw('id', $ids)->update(['profile_option_id' => null, 'value' => null, 'value_datetime' => null, 'updated_at' => now()]);
            $after = end($ids);
        } while (count($ids) === self::CHUNK);
    }

    /** The rows of the same member and field that the option does not take with it. */
    private function staying(int $optionId): Closure
    {
        return fn (Builder $other) => $other->from('member_profiles as other')
            // The `+ 0` for the reason in FieldRows.
            ->whereRaw('other.member_id = member_profiles.member_id AND other.profile_id + 0 = member_profiles.profile_id')
            ->where(fn (Builder $kept) => $kept->whereNull('other.profile_option_id')->orWhere('other.profile_option_id', '<>', $optionId));
    }
}
