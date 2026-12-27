<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which talk messages were written, by the key their page sent with them (docs/internals/group-talk.md, "Sent once"). */
return new class extends Migration
{
    public function up(): void
    {
        // Steps of their own: MySQL makes the keys after the table, so a run can be cut off in between.
        if (! Schema::hasTable('group_message_sends')) {
            Schema::create('group_message_sends', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('member_id');
                $table->char('send_key', 32);
                $table->unsignedBigInteger('group_message_id')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasIndex('group_message_sends', ['member_id', 'send_key'])) {
            Schema::table('group_message_sends', fn (Blueprint $table) => $table->unique(['member_id', 'send_key']));
        }
        foreach (['group_message_id', 'created_at'] as $column) {
            if (! Schema::hasIndex('group_message_sends', [$column])) {
                Schema::table('group_message_sends', fn (Blueprint $table) => $table->index($column));
            }
        }
        $keys = collect(Schema::getForeignKeys('group_message_sends'));
        if (! $keys->contains('columns', ['member_id'])) {
            Schema::table('group_message_sends', fn (Blueprint $table) => $table->foreign('member_id')->references('id')->on('members')->cascadeOnDelete());
        }
        if (! $keys->contains('columns', ['group_message_id'])) {
            Schema::table('group_message_sends', fn (Blueprint $table) => $table->foreign('group_message_id')->references('id')->on('group_messages')->nullOnDelete());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('group_message_sends');
    }
};
