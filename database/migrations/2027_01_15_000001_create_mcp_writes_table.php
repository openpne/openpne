<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which tool calls wrote something, so that one made again after a lost answer does not (docs/internals/mcp.md, "Written once"). */
return new class extends Migration
{
    public function up(): void
    {
        // Steps of their own: MySQL makes the keys after the table, so a run can be cut off in between.
        if (! Schema::hasTable('mcp_writes')) {
            Schema::create('mcp_writes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('member_id');
                $table->char('call_hash', 64);
                $table->string('made', 40);
                $table->unsignedBigInteger('made_id');
                $table->dateTime('created_at');
            });
        }
        if (! Schema::hasIndex('mcp_writes', ['member_id', 'call_hash'])) {
            Schema::table('mcp_writes', fn (Blueprint $table) => $table->unique(['member_id', 'call_hash']));
        }
        if (! Schema::hasIndex('mcp_writes', ['created_at'])) {
            Schema::table('mcp_writes', fn (Blueprint $table) => $table->index('created_at'));
        }
        if (! collect(Schema::getForeignKeys('mcp_writes'))->contains('columns', ['member_id'])) {
            Schema::table('mcp_writes', fn (Blueprint $table) => $table->foreign('member_id')->references('id')->on('members')->cascadeOnDelete());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_writes');
    }
};
