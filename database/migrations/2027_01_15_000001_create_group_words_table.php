<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('group_words')) {
            return;
        }
        Schema::create('group_words', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->string('word', 40);
            $table->string('meaning', 200);
            // The message it was first said in. The word outlives it.
            $table->foreignId('group_message_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->foreignId('member_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['group_id', 'word']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_words');
    }
};
