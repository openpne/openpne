<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The session store writes a Unix time, which leaves a signed 32-bit column in January 2038; SQLite's integers are 64-bit. */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('sessions', fn (Blueprint $table) => $table->bigInteger('last_activity')->change());
        }
    }

    /** The release before writes the wider column as well, and a time past 2038 has no way back. */
    public function down(): void {}
};
