<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-todo.md, "From a talk message". */
return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        if (! Schema::hasColumn('todos', 'group_message_id')) {
            Schema::table('todos', function (Blueprint $table): void {
                // The message it was made from. One to-do each, so that two members pressing at once make one.
                $table->unsignedBigInteger('group_message_id')->nullable();
            });
        }
        if (! Schema::hasIndex('todos', ['group_message_id'], 'unique')) {
            Schema::table('todos', function (Blueprint $table): void {
                $table->unique('group_message_id');
            });
        }
        if (! collect(Schema::getForeignKeys('todos'))->contains('columns', ['group_message_id'])) {
            Schema::table('todos', function (Blueprint $table): void {
                $table->foreign('group_message_id')->references('id')->on('group_messages')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('todos', function (Blueprint $table): void {
            // In this order: MySQL keeps the index while the key needs it.
            $table->dropForeign(['group_message_id']);
            $table->dropUnique(['group_message_id']);
            $table->dropColumn('group_message_id');
        });
    }
};
