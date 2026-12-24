<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Three questions a database with little memory answered by reading rows from the disk each time.
 *
 * - Which groups have a newer talk message by someone else, on every page: with the author in the index, no message is
 *   read (docs/internals/group-talk.md, "Two different numbers"). Added before the old index goes, as the
 *   foreign key on group_id needs one that leads with it.
 * - Every member's birthday, on Modern's home.
 * - What was sent to an open conversation since the last look, asked every few seconds: every message the two ever
 *   sent to anyone was read (docs/internals/direct-messages.md, "A conversation is two arms over one table").
 */
return new class extends Migration
{
    private const string WITH_AUTHOR = 'group_messages_group_id_created_at_id_member_id_index';

    private const string WITHOUT_AUTHOR = 'group_messages_group_id_created_at_id_index';

    private const string BIRTHDAYS = 'member_profiles_profile_id_value_datetime_index';

    private const string SENT = 'direct_messages_sender_id_is_draft_created_at_id_index';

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
        if (! Schema::hasIndex('direct_messages', self::SENT)) {
            Schema::table('direct_messages', fn (Blueprint $table) => $table->index(['sender_id', 'is_draft', 'created_at', 'id'], self::SENT));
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
        if (Schema::hasIndex('direct_messages', self::SENT)) {
            Schema::table('direct_messages', fn (Blueprint $table) => $table->dropIndex(self::SENT));
        }
    }
};
