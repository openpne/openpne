<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UNIQUE = 'notifications_aggregate_unique';

    // Every step checks the schema first, so a run interrupted between the two DDL statements resumes where it stopped.
    public function up(): void
    {
        if (! Schema::hasColumn('notifications', 'aggregate_key')) {
            Schema::table('notifications', fn (Blueprint $table) => $table->string('aggregate_key', 64)->nullable());
        }
        if (! Schema::hasIndex('notifications', self::UNIQUE)) {
            Schema::table('notifications', fn (Blueprint $table) => $table->unique(['notifiable_type', 'notifiable_id', 'aggregate_key'], self::UNIQUE));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('notifications', self::UNIQUE)) {
            Schema::table('notifications', fn (Blueprint $table) => $table->dropUnique(self::UNIQUE));
        }
        if (Schema::hasColumn('notifications', 'aggregate_key')) {
            Schema::table('notifications', fn (Blueprint $table) => $table->dropColumn('aggregate_key'));
        }
    }
};
