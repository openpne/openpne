<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const WITH_TYPE = 'notifications_notifiable_unread_type_index';

    private const WITHOUT_TYPE = 'notifications_notifiable_read_at_index';

    // Every step checks the schema first, so a run interrupted between the two DDL statements resumes where it stopped.
    public function up(): void
    {
        if (! Schema::hasIndex('notifications', self::WITH_TYPE)) {
            Schema::table('notifications', fn (Blueprint $table) => $table->index(['notifiable_type', 'notifiable_id', 'read_at', 'type'], self::WITH_TYPE));
        }
        if (Schema::hasIndex('notifications', self::WITHOUT_TYPE)) {
            Schema::table('notifications', fn (Blueprint $table) => $table->dropIndex(self::WITHOUT_TYPE));
        }
    }

    public function down(): void
    {
        if (! Schema::hasIndex('notifications', self::WITHOUT_TYPE)) {
            Schema::table('notifications', fn (Blueprint $table) => $table->index(['notifiable_type', 'notifiable_id', 'read_at'], self::WITHOUT_TYPE));
        }
        if (Schema::hasIndex('notifications', self::WITH_TYPE)) {
            Schema::table('notifications', fn (Blueprint $table) => $table->dropIndex(self::WITH_TYPE));
        }
    }
};
