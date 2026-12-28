<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-calendar.md, "A member's own". */
return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        $table = 'group_calendar_entries';
        if (! collect(Schema::getColumns($table))->firstWhere('name', 'group_id')['nullable']) {
            Schema::table($table, fn (Blueprint $table) => $table->unsignedBigInteger('group_id')->nullable()->change());
        }
        if (! Schema::hasColumn($table, 'owner_id')) {
            // Whose it is where it is no group's. Not member_id, which outlives who wrote a group's entry.
            Schema::table($table, fn (Blueprint $table) => $table->unsignedBigInteger('owner_id')->nullable());
        }
        if (! Schema::hasIndex($table, ['owner_id', 'start_date'])) {
            Schema::table($table, fn (Blueprint $table) => $table->index(['owner_id', 'start_date']));
        }
        if (! collect(Schema::getForeignKeys($table))->contains('columns', ['owner_id'])) {
            Schema::table($table, fn (Blueprint $table) => $table->foreign('owner_id')->references('id')->on('members')->cascadeOnDelete());
        }
    }

    public function down(): void
    {
        DB::table('group_calendar_entries')->whereNull('group_id')->delete();
        Schema::table('group_calendar_entries', function (Blueprint $table): void {
            // In this order: MySQL keeps the index while the key needs it.
            $table->dropForeign(['owner_id']);
            $table->dropIndex(['owner_id', 'start_date']);
            $table->dropColumn('owner_id');
        });
        Schema::table('group_calendar_entries', fn (Blueprint $table) => $table->unsignedBigInteger('group_id')->nullable(false)->change());
    }
};
