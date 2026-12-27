<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-boards.md, "People without an account". */
return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        $table = 'group_event_non_members';
        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('group_event_id');
                $table->unsignedBigInteger('group_event_slot_id')->nullable();
                $table->string('name', 100);
                $table->datetimes();
            });
        }
        foreach (['group_event_id' => 'group_events', 'group_event_slot_id' => 'group_event_slots'] as $column => $of) {
            if (! Schema::hasIndex($table, [$column])) {
                Schema::table($table, fn (Blueprint $table) => $table->index($column));
            }
            if (! collect(Schema::getForeignKeys($table))->contains('columns', [$column])) {
                Schema::table($table, function (Blueprint $table) use ($column, $of): void {
                    $key = $table->foreign($column)->references('id')->on($of);
                    $column === 'group_event_id' ? $key->cascadeOnDelete() : $key->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('group_event_non_members');
    }
};
