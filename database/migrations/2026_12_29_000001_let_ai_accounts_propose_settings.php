<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/ai-proposals.md. */
return new class extends Migration
{
    // Each step looks first, so a run that was cut off goes on.
    public function up(): void
    {
        if (! Schema::hasColumn('members', 'proposes_settings_since')) {
            Schema::table('members', fn (Blueprint $table) => $table->dateTime('proposes_settings_since')->nullable());
        }
        if (! Schema::hasIndex('members', ['proposes_settings_since'])) {
            Schema::table('members', fn (Blueprint $table) => $table->index('proposes_settings_since'));
        }
        if (! Schema::hasColumn('ai_proposals', 'setting')) {
            Schema::table('ai_proposals', function (Blueprint $table) {
                // The setting to change, with its value at the time and the one proposed.
                $table->json('setting')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('ai_proposals', function (Blueprint $table) {
            $table->dropColumn('setting');
        });
        Schema::table('members', function (Blueprint $table) {
            $table->dropIndex(['proposes_settings_since']);
            $table->dropColumn('proposes_settings_since');
        });
    }
};
