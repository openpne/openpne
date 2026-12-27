<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Null is the color of the group (docs/internals/group-calendar.md, "Colors"). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('group_calendar_entries', 'color')) {
            Schema::table('group_calendar_entries', fn (Blueprint $table) => $table->string('color', 16)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('group_calendar_entries', fn (Blueprint $table) => $table->dropColumn('color'));
    }
};
