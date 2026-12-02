<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('mfa_reset_requests');

        // An administrator's saved copy of the link's mail would never be read again.
        $saved = DB::table('mail_templates')->where('key', 'mfa-reset-link')->select('id');
        DB::table('mail_template_translations')->whereIn('mail_template_id', $saved)->delete();
        DB::table('mail_templates')->where('key', 'mfa-reset-link')->delete();
    }

    /** The table comes back empty, in its current form; a deleted saved mail does not. */
    public function down(): void
    {
        Schema::create('mfa_reset_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('token')->unique();
            $table->dateTime('created_at')->nullable();
        });
    }
};
