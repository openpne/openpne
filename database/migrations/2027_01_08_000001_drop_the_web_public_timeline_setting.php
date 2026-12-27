<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The key is a literal because its enum case is gone. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sns_settings')->where('key', 'timeline_allow_web_public')->delete();
    }

    /** The choice is not kept anywhere, so there is nothing to put back. */
    public function down(): void {}
};
