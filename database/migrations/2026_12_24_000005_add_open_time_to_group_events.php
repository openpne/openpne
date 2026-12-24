<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The time of day an event starts as H:i text, so that every engine stores, sorts and copies the same
 * value; null when nobody gave one (docs/internals/group-boards.md, "When an event starts").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('group_events', function (Blueprint $table): void {
            $table->string('open_time', 5)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('group_events', function (Blueprint $table): void {
            $table->dropColumn('open_time');
        });
    }
};
