<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-todo.md, "A star". */
return new class extends Migration
{
    public function up(): void
    {
        // A run that was cut off goes on from here.
        if (! Schema::hasColumn('todos', 'is_starred')) {
            Schema::table('todos', function (Blueprint $table): void {
                $table->boolean('is_starred')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('todos', function (Blueprint $table): void {
            $table->dropColumn('is_starred');
        });
    }
};
