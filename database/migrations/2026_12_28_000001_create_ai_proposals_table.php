<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/ai-proposals.md. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            // An AI account an administrator lets propose, and since when.
            $table->dateTime('proposes_since')->nullable()->index();
        });

        Schema::create('ai_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposer_id')->index()->constrained('members')->cascadeOnDelete();
            $table->string('action', 32);
            // Whose post it is, or whose login; null for a post whose author has withdrawn.
            $table->foreignId('member_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->json('posts');
            $table->string('category', 32);
            // The AI's words, emptied once the proposal is decided.
            $table->text('explanation')->nullable();
            $table->string('state', 16)->index();
            $table->string('target', 64)->index();
            // The target while the proposal waits, so that one target never waits twice.
            $table->string('waiting_target', 64)->nullable()->unique();
            $table->string('fingerprint', 64);
            $table->dateTime('expires_at')->index();
            $table->foreignId('decided_by')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();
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
