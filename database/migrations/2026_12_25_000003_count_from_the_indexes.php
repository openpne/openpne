<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * More questions answered from an index alone, where a database with little memory read the rows from the disk.
 *
 * - The reactions under each post of a list, on every feed, talk and board: which, how many, since when, by whom.
 * - The time of the last comment on each diary the member commented on (docs/internals/diary.md, "The comment-history
 *   box").
 */
return new class extends Migration
{
    private const array ADDED = [
        'reactions' => ['reactions_totals_index', ['reactable_type', 'reactable_id', 'emoji', 'created_at', 'member_id']],
        'diary_comments' => ['diary_comments_diary_id_created_at_member_id_index', ['diary_id', 'created_at', 'member_id']],
    ];

    public function up(): void
    {
        foreach (self::ADDED as $table => [$name, $columns]) {
            if (! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::ADDED as $table => [$name]) {
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }
};
