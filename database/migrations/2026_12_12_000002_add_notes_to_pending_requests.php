<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'friend_requests' => ['note', null],
        'group_join_requests' => ['note', null],
        'groups' => ['pending_admin_note', 'pending_admin_member_id'],
    ];

    // Every column checks the schema first, so a run interrupted between the DDL statements resumes where it stopped.
    public function up(): void
    {
        foreach (self::COLUMNS as $table => [$column, $after]) {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $t) use ($column, $after) {
                    $added = $t->text($column)->nullable();
                    if ($after !== null) {
                        $added->after($after);
                    }
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => [$column]) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
