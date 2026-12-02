<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** A saved copy of the sign-in code mail would never be read again. */
    public function up(): void
    {
        $saved = DB::table('mail_templates')->where('key', 'login-code')->select('id');
        DB::table('mail_template_translations')->whereIn('mail_template_id', $saved)->delete();
        DB::table('mail_templates')->where('key', 'login-code')->delete();
    }

    public function down(): void {}
};
