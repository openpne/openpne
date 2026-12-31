<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-todo.md, "In an order of their own". */
return new class extends Migration
{
    public function up(): void
    {
        // A run that was cut off goes on from here.
        foreach (['todo_lists', 'todos'] as $name) {
            if (! Schema::hasColumn($name, 'position')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->unsignedInteger('position')->default(0);
                });
            }
        }
        // What is on a list already keeps its order, the oldest first, and only what comes from now on goes above it.
        DB::table('todos')->where('position', 0)->update(['position' => DB::raw('id')]);
    }

    public function down(): void
    {
        foreach (['todo_lists', 'todos'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('position');
            });
        }
    }
};
