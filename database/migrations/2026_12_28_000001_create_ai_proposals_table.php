<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/ai-proposals.md. */
return new class extends Migration
{
    // A run that was cut off goes on from here: each step looks first, and a table is made anew.
    public function up(): void
    {
        if (! Schema::hasColumn('members', 'proposes_since')) {
            Schema::table('members', function (Blueprint $table) {
                // An AI account an administrator lets propose, and since when.
                $table->dateTime('proposes_since')->nullable();
            });
        }
        if (! Schema::hasIndex('members', ['proposes_since'])) {
            Schema::table('members', fn (Blueprint $table) => $table->index('proposes_since'));
        }

        Schema::dropIfExists('ai_proposals');
        Schema::create('ai_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposer_id')->index()->constrained('members')->cascadeOnDelete();
            $table->string('action', 32);
            // Whose post it is, or whose login; null once that member has withdrawn, as the post can outlive them.
            $table->foreignId('member_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->json('posts');
            $table->string('category', 32);
            // The AI's words, emptied once the proposal is decided.
            $table->text('explanation')->nullable();
            $table->string('state', 16)->index();
            $table->string('target', 64)->index();
            // The target while the proposal waits, so that one target never waits twice.
            $table->string('waiting_target', 64)->nullable()->unique();
            $table->dateTime('expires_at')->index();
            $table->foreignId('decided_by')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->datetimes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_proposals');
        Schema::table('members', function (Blueprint $table) {
            $table->dropIndex(['proposes_since']);
            $table->dropColumn('proposes_since');
        });
    }
};
