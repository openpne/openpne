<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A change already in flight takes the member's current generation, so adding the column ends no link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_change_requests', function (Blueprint $table) {
            $table->unsignedInteger('member_session_generation')->default(0)->after('member_id');
        });

        DB::table('email_change_requests')->update([
            'member_session_generation' => DB::raw('(select session_generation from members where members.id = email_change_requests.member_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('email_change_requests', function (Blueprint $table) {
            $table->dropColumn('member_session_generation');
        });
    }
};
