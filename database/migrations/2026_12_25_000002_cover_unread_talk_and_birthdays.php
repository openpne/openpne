<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Both are read from the index alone. Every page asks which groups have a newer message by someone else, and read
 * the messages themselves for their author (docs/internals/group-talk.md, "Two different numbers"); Modern's home asks
 * every member's birthday. A database with little memory reads the rows from the disk each time.
 *
 * Added before the old one goes: the foreign key on group_id needs an index that leads with it.
 */
return new class extends Migration
{
    private const string WITH_AUTHOR = 'group_messages_group_id_created_at_id_member_id_index';

    private const string WITHOUT_AUTHOR = 'group_messages_group_id_created_at_id_index';

    private const string BIRTHDAYS = 'member_profiles_profile_id_value_datetime_index';

    public function up(): void
    {
        if (! Schema::hasIndex('group_messages', self::WITH_AUTHOR)) {
            Schema::table('group_messages', fn (Blueprint $table) => $table->index(['group_id', 'created_at', 'id', 'member_id'], self::WITH_AUTHOR));
        }
        if (Schema::hasIndex('group_messages', self::WITHOUT_AUTHOR)) {
            Schema::table('group_messages', fn (Blueprint $table) => $table->dropIndex(self::WITHOUT_AUTHOR));
        }
        if (! Schema::hasIndex('member_profiles', self::BIRTHDAYS)) {
            Schema::table('member_profiles', fn (Blueprint $table) => $table->index(['profile_id', 'value_datetime', 'visibility', 'member_id'], self::BIRTHDAYS));
        }
    }

    public function down(): void
    {
        if (! Schema::hasIndex('group_messages', self::WITHOUT_AUTHOR)) {
            Schema::table('group_messages', fn (Blueprint $table) => $table->index(['group_id', 'created_at', 'id'], self::WITHOUT_AUTHOR));
        }
        if (Schema::hasIndex('group_messages', self::WITH_AUTHOR)) {
            Schema::table('group_messages', fn (Blueprint $table) => $table->dropIndex(self::WITH_AUTHOR));
        }
        // MySQL let go of its own index of the foreign key when up() gave it one that serves.
        if (DB::getDriverName() !== 'sqlite' && ! Schema::hasIndex('member_profiles', ['profile_id'])) {
            Schema::table('member_profiles', fn (Blueprint $table) => $table->index('profile_id', 'member_profiles_profile_id_foreign'));
        }
        if (Schema::hasIndex('member_profiles', self::BIRTHDAYS)) {
            Schema::table('member_profiles', fn (Blueprint $table) => $table->dropIndex(self::BIRTHDAYS));
        }
    }
};
