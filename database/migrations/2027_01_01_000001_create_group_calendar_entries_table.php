<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-calendar.md. */
return new class extends Migration
{
    public function up(): void
    {
        // A run that was cut off makes the table anew.
        Schema::dropIfExists('group_calendar_entries');
        Schema::create('group_calendar_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            // The entry is the group's, so it stays when who wrote it or last changed it withdraws.
            $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->foreignId('editor_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->string('title', 200);
            // Days and times of day as written, on the site's clock, as an event's are.
            $table->dateTime('start_date');
            $table->dateTime('end_date');
            $table->string('start_time', 5)->nullable();
            $table->string('end_time', 5)->nullable();
            $table->string('place', 200)->nullable();
            $table->text('note')->nullable();
            $table->datetimes();
            $table->index(['group_id', 'start_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_calendar_entries');
    }
};
