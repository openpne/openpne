<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('friend_requests', function (Blueprint $table) {
            $table->text('note')->nullable();
        });
        Schema::table('group_join_requests', function (Blueprint $table) {
            $table->text('note')->nullable();
        });
        Schema::table('groups', function (Blueprint $table) {
            $table->text('pending_admin_note')->nullable()->after('pending_admin_member_id');
        });
    }

    public function down(): void
    {
        Schema::table('friend_requests', function (Blueprint $table) {
            $table->dropColumn('note');
        });
        Schema::table('group_join_requests', function (Blueprint $table) {
            $table->dropColumn('note');
        });
        Schema::table('groups', function (Blueprint $table) {
            $table->dropColumn('pending_admin_note');
        });
    }
};
