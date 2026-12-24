<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* The time of day an event starts; null when nobody gave one (docs/internals/group-boards.md, "When an event starts"). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('group_events', function (Blueprint $table): void {
            $table->time('open_time')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('group_events', function (Blueprint $table): void {
            $table->dropColumn('open_time');
        });
    }
};
