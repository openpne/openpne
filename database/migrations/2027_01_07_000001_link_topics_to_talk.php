<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-talk.md, "Keeping what was said". */
return new class extends Migration
{
    private const COLUMNS = ['talk_from_id', 'talk_to_id'];

    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('group_topics', $column)) {
                Schema::table('group_topics', fn (Blueprint $table) => $table->unsignedBigInteger($column)->nullable());
            }
            if (! Schema::hasIndex('group_topics', [$column])) {
                Schema::table('group_topics', fn (Blueprint $table) => $table->index($column));
            }
            if (! collect(Schema::getForeignKeys('group_topics'))->contains('columns', [$column])) {
                Schema::table('group_topics', fn (Blueprint $table) => $table->foreign($column)->references('id')->on('group_messages')->nullOnDelete());
            }
        }
    }

    public function down(): void
    {
        Schema::table('group_topics', function (Blueprint $table): void {
            $table->dropForeign(['talk_from_id']);
            $table->dropForeign(['talk_to_id']);
            $table->dropIndex(['talk_from_id']);
            $table->dropIndex(['talk_to_id']);
            $table->dropColumn(self::COLUMNS);
        });
    }
};
