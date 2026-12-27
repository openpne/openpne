<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The polls a member has put away unanswered (docs/internals/home-issues.md, "Waiting for your answer"). */
return new class extends Migration
{
    public function up(): void
    {
        // Steps of their own: MySQL makes the keys after the table, so a run can be cut off in between.
        if (! Schema::hasTable('poll_passes')) {
            Schema::create('poll_passes', function (Blueprint $table): void {
                $table->unsignedBigInteger('member_id');
                $table->unsignedBigInteger('poll_id');
                $table->primary(['member_id', 'poll_id']);
            });
        }
        if (! Schema::hasIndex('poll_passes', ['poll_id'])) {
            Schema::table('poll_passes', fn (Blueprint $table) => $table->index('poll_id'));
        }
        foreach (['member_id' => 'members', 'poll_id' => 'polls'] as $column => $parent) {
            if (! collect(Schema::getForeignKeys('poll_passes'))->contains('columns', [$column])) {
                Schema::table('poll_passes', fn (Blueprint $table) => $table->foreign($column)->references('id')->on($parent)->cascadeOnDelete());
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('poll_passes');
    }
};
