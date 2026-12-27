<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-boards.md, "The waiting list of a full event". */
return new class extends Migration
{
    public function up(): void
    {
        // A run that was cut off makes the table anew.
        Schema::dropIfExists('group_event_waits');
        Schema::create('group_event_waits', function (Blueprint $table): void {
            // The order of the list.
            $table->id();
            $table->foreignId('group_event_id')->constrained('group_events')->cascadeOnDelete();
            $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
            $table->datetimes();
            $table->unique(['group_event_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_event_waits');
    }
};
