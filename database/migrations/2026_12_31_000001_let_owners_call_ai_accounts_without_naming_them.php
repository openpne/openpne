<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/ai-calls.md. */
return new class extends Migration
{
    // Each column is looked for first, so that a run that was cut off goes on from here.
    public function up(): void
    {
        if (! Schema::hasColumn('group_members', 'hears_owner')) {
            Schema::table('group_members', function (Blueprint $table) {
                // The seat of an AI account that whatever its owner writes in the group calls.
                $table->boolean('hears_owner')->default(false);
            });
        }
        if (! Schema::hasColumn('ai_calls', 'act')) {
            Schema::table('ai_calls', function (Blueprint $table) {
                $table->string('act', 16)->default('wrote');
            });
        }
        if (! Schema::hasColumn('ai_calls', 'poll_id')) {
            Schema::table('ai_calls', function (Blueprint $table) {
                // The poll of its own that was voted in.
                $table->unsignedBigInteger('poll_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('ai_calls', fn (Blueprint $table) => $table->dropColumn(['act', 'poll_id']));
        Schema::table('group_members', fn (Blueprint $table) => $table->dropColumn('hears_owner'));
    }
};
