<?php

declare(strict_types=1);

namespace App\Features\Profile\Queries;

use App\Models\Profile;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * What a query over `member_profiles` takes from a field that has several rows of one member, as the
 * profile page reads it: the first row, by id, speaks for the field
 * (docs/internals/member-profile.md, "Storage model").
 *
 * The `+ 0` keeps the lookup on the index by member. Without statistics, SQLite and MySQL would
 * otherwise walk the field's rows of every member, or the primary key, for each row they look at.
 */
final class FieldRows
{
    /** SQL of the audience of the field a `member_profiles` row belongs to. */
    public static function audience(Profile $field): string
    {
        $default = $field->default_visibility->value;

        return $field->is_edit_public_flag
            ? 'COALESCE((SELECT opening.visibility FROM member_profiles AS opening'
                .' WHERE opening.member_id = member_profiles.member_id AND opening.profile_id + 0 = member_profiles.profile_id'
                ." ORDER BY opening.id + 0 LIMIT 1), {$default})"
            : (string) $default;
    }

    /** Leaves out every `member_profiles` row but the first of its member and field. */
    public static function firstOnly(Builder $query): void
    {
        $query->whereRaw('member_profiles.id = (SELECT MIN(opening.id + 0) FROM member_profiles AS opening WHERE opening.member_id = member_profiles.member_id AND opening.profile_id + 0 = member_profiles.profile_id)');
    }
}
