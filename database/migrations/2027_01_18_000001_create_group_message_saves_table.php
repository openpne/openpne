<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The talk messages each member put aside to read later (docs/internals/group-talk.md, "Read later"). */
return new class extends Migration
{
    public function up(): void
    {
        // Steps of their own: MySQL makes the keys after the table, so a run can be cut off in between.
        if (! Schema::hasTable('group_message_saves')) {
            Schema::create('group_message_saves', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('member_id');
                $table->unsignedBigInteger('group_message_id');
                $table->dateTime('created_at')->nullable();
            });
        }
        if (! Schema::hasIndex('group_message_saves', ['member_id', 'group_message_id'])) {
            Schema::table('group_message_saves', fn (Blueprint $table) => $table->unique(['member_id', 'group_message_id']));
        }
        if (! Schema::hasIndex('group_message_saves', ['group_message_id'])) {
            Schema::table('group_message_saves', fn (Blueprint $table) => $table->index('group_message_id'));
        }
        $keys = collect(Schema::getForeignKeys('group_message_saves'));
        foreach (['member_id' => 'members', 'group_message_id' => 'group_messages'] as $column => $of) {
            if (! $keys->contains('columns', [$column])) {
                Schema::table('group_message_saves', fn (Blueprint $table) => $table->foreign($column)->references('id')->on($of)->cascadeOnDelete());
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('group_message_saves');
    }
};
