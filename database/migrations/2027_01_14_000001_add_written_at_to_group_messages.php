<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a message that waited on its author's device was written (docs/internals/offline.md, "Order and time"). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('group_messages', 'written_at')) {
            Schema::table('group_messages', fn (Blueprint $table) => $table->dateTime('written_at')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('group_messages', fn (Blueprint $table) => $table->dropColumn('written_at'));
    }
};
