<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-boards.md, "The waiting list of a full event". */
return new class extends Migration
{
    public function up(): void
    {
        // A run that was cut off goes on from here.
        if (! Schema::hasColumn('group_events', 'accepts_waiting')) {
            Schema::table('group_events', fn (Blueprint $table) => $table->boolean('accepts_waiting')->default(true));
        }
    }

    public function down(): void
    {
        Schema::table('group_events', fn (Blueprint $table) => $table->dropColumn('accepts_waiting'));
    }
};
