<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A mute let mentions through, so it becomes 'mentions' and its member goes on being told of the same things.
 * Null is no choice. The index answers "does anyone here want every message" on a site that sends none by
 * default. Each step asks whether it is done, since MySQL keeps the steps of a run that was cut off.
 */
return new class extends Migration
{
    private const INDEX = ['group_id', 'talk_notify_level'];

    public function up(): void
    {
        if (! Schema::hasColumn('group_members', 'talk_notify_level')) {
            Schema::table('group_members', fn (Blueprint $table) => $table->string('talk_notify_level', 16)->nullable());
        }

        if (! Schema::hasIndex('group_members', self::INDEX)) {
            Schema::table('group_members', fn (Blueprint $table) => $table->index(self::INDEX));
        }

        if (Schema::hasColumn('group_members', 'is_talk_muted')) {
            DB::table('group_members')->where('is_talk_muted', true)->update(['talk_notify_level' => 'mentions']);
            Schema::table('group_members', fn (Blueprint $table) => $table->dropColumn('is_talk_muted'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('group_members', 'is_talk_muted')) {
            Schema::table('group_members', fn (Blueprint $table) => $table->boolean('is_talk_muted')->default(false));
        }

        if (Schema::hasIndex('group_members', self::INDEX)) {
            Schema::table('group_members', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }

        if (Schema::hasColumn('group_members', 'talk_notify_level')) {
            DB::table('group_members')->whereIn('talk_notify_level', ['mentions', 'none'])->update(['is_talk_muted' => true]);
            Schema::table('group_members', fn (Blueprint $table) => $table->dropColumn('talk_notify_level'));
        }
    }
};
