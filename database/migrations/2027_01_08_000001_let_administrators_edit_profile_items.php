<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/member-profile.md, "What an administrator may edit". */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('profiles', 'is_admin_editable')) {
            Schema::table('profiles', fn (Blueprint $table) => $table->boolean('is_admin_editable')->default(false));
        }
    }

    public function down(): void
    {
        Schema::table('profiles', fn (Blueprint $table) => $table->dropColumn('is_admin_editable'));
    }
};
