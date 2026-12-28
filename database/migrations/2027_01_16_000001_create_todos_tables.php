<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-todo.md. */
return new class extends Migration
{
    public function up(): void
    {
        // A run that was cut off makes the tables anew.
        $this->down();
        Schema::create('todo_lists', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->index()->constrained('groups')->cascadeOnDelete();
            $table->string('name', 60);
            // Lines to tick alone, as of shopping: no assignee and no day.
            $table->boolean('is_plain')->default(false);
            $table->datetimes();
        });
        Schema::create('todos', function (Blueprint $table): void {
            $table->id();
            // Of a list of a group, or one member's own: exactly one of the two is set.
            $table->foreignId('todo_list_id')->nullable()->constrained('todo_lists')->cascadeOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('members')->cascadeOnDelete();
            // The to-do is the group's, so it stays when any of these withdraws.
            $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('done_by_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->string('title', 200);
            $table->text('note')->nullable();
            // A day as written, on the site's clock, as an event's is.
            $table->dateTime('due_date')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->datetimes();
            $table->index(['todo_list_id', 'done_at']);
            $table->index(['owner_id', 'done_at']);
            $table->index(['assignee_id', 'done_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('todos');
        Schema::dropIfExists('todo_lists');
    }
};
