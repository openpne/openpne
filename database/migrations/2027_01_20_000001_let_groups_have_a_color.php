<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Null is a group whose managers picked none (docs/internals/modern-look.md, "Color"). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('groups', 'color')) {
            Schema::table('groups', fn (Blueprint $table) => $table->string('color', 16)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('groups', fn (Blueprint $table) => $table->dropColumn('color'));
    }
};
