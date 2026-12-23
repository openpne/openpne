<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dateTime('browser_recorded_at')->nullable()->after('last_login_at');
        });
        Schema::table('known_browsers', function (Blueprint $table) {
            // Unix seconds from the app clock.
            $table->unsignedBigInteger('unmailed_at')->nullable();
            $table->string('unmailed_device', 64)->nullable();
        });

        DB::table('members')->whereIn('id', DB::table('known_browsers')->select('member_id'))->update(['browser_recorded_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('known_browsers', function (Blueprint $table) {
            $table->dropColumn(['unmailed_at', 'unmailed_device']);
        });
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn('browser_recorded_at');
        });
    }
};
