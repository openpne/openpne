<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-boards.md, "Slots of an event". */
return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        if (! Schema::hasTable('group_event_slots')) {
            Schema::create('group_event_slots', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('group_event_id');
                $table->string('name', 100);
                $table->unsignedInteger('capacity')->nullable();
                $table->unsignedSmallInteger('position');
                $table->datetimes();
            });
        }
        // Steps of their own: MySQL makes an index and a key after the table, so a run can be cut off in between.
        if (! Schema::hasIndex('group_event_slots', ['group_event_id'])) {
            Schema::table('group_event_slots', function (Blueprint $table): void {
                $table->index('group_event_id');
            });
        }
        if (! collect(Schema::getForeignKeys('group_event_slots'))->contains('columns', ['group_event_id'])) {
            Schema::table('group_event_slots', function (Blueprint $table): void {
                $table->foreign('group_event_id')->references('id')->on('group_events')->cascadeOnDelete();
            });
        }
        foreach (['group_event_members', 'group_event_waits'] as $name) {
            if (! Schema::hasColumn($name, 'group_event_slot_id')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->unsignedBigInteger('group_event_slot_id')->nullable();
                });
            }
            if (! Schema::hasIndex($name, ['group_event_slot_id'])) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->index('group_event_slot_id');
                });
            }
            if (! collect(Schema::getForeignKeys($name))->contains('columns', ['group_event_slot_id'])) {
                Schema::table($name, function (Blueprint $table) use ($name): void {
                    $key = $table->foreign('group_event_slot_id')->references('id')->on('group_event_slots');
                    // Nobody loses their place in the event; a turn is a turn for that slot only.
                    $name === 'group_event_members' ? $key->nullOnDelete() : $key->cascadeOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['group_event_members', 'group_event_waits'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                // In this order: MySQL keeps the index while the key needs it.
                $table->dropForeign(['group_event_slot_id']);
                $table->dropIndex(['group_event_slot_id']);
                $table->dropColumn('group_event_slot_id');
            });
        }
        Schema::dropIfExists('group_event_slots');
    }
};
