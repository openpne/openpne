<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who is in the voice call of a talk, and what their browsers say to one another to connect (docs/internals/talk-calls.md). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('talk_call_people')) {
            Schema::create('talk_call_people', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('group_id')->index()->constrained()->cascadeOnDelete();
                // One call at a time, on one device.
                $table->foreignId('member_id')->unique()->constrained()->cascadeOnDelete();
                $table->dateTime('seen_at');
                $table->dateTime('created_at')->nullable();
            });
        }
        if (! Schema::hasTable('talk_call_signals')) {
            Schema::create('talk_call_signals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('from_id')->index()->constrained('talk_call_people')->cascadeOnDelete();
                $table->foreignId('to_id')->index()->constrained('talk_call_people')->cascadeOnDelete();
                $table->text('body');
                $table->dateTime('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('talk_call_signals');
        Schema::dropIfExists('talk_call_people');
    }
};
