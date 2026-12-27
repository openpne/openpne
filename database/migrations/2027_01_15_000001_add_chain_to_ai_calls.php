<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many calls by AI accounts led to one (docs/internals/ai-calls.md, "AI answering AI"). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ai_calls', 'chain')) {
            return;
        }

        Schema::table('ai_calls', function (Blueprint $table) {
            $table->unsignedSmallInteger('chain')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ai_calls', fn (Blueprint $table) => $table->dropColumn('chain'));
    }
};
