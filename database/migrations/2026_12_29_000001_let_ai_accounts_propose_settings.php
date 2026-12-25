<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/ai-proposals.md. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dateTime('proposes_settings_since')->nullable()->index();
        });
        Schema::table('ai_proposals', function (Blueprint $table) {
            // The setting to change, with its value at the time and the one proposed.
            $table->json('setting')->nullable();
        });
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
