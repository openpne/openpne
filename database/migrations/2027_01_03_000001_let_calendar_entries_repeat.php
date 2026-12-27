<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-calendar.md, "Repeats". */
return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        if (! Schema::hasColumn('group_calendar_entries', 'repeats')) {
            Schema::table('group_calendar_entries', function (Blueprint $table): void {
                // App\Features\GroupCalendar\Repeat, or null for an entry of its days alone.
                $table->string('repeats', 16)->nullable();
            });
        }
        if (! Schema::hasColumn('group_calendar_entries', 'repeats_until')) {
            Schema::table('group_calendar_entries', function (Blueprint $table): void {
                // The last day it may begin on.
                $table->dateTime('repeats_until')->nullable();
            });
        }
        if (! Schema::hasColumn('group_calendar_entries', 'skipped_days')) {
            Schema::table('group_calendar_entries', function (Blueprint $table): void {
                // The days (Y-m-d) it would begin on and does not, as JSON.
                $table->text('skipped_days')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('group_calendar_entries', function (Blueprint $table): void {
            $table->dropColumn(['repeats', 'repeats_until', 'skipped_days']);
        });
    }
};
