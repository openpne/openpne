<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* A poll belongs to the one post it was made in; `pollable` carries no foreign key, as a reaction's content does not. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('polls', function (Blueprint $table): void {
            $table->id();
            $table->string('pollable_type', 64);
            $table->unsignedBigInteger('pollable_id');
            $table->string('question', 100);
            $table->boolean('is_multiple');
            $table->boolean('shows_names');
            // When it is to end by itself, and when its author ended it.
            $table->dateTime('closes_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->datetimes();
            $table->unique(['pollable_type', 'pollable_id']);
        });

        Schema::create('poll_options', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('poll_id')->constrained('polls')->cascadeOnDelete();
            $table->unsignedTinyInteger('number');
            $table->string('label', 60);
            $table->unique(['poll_id', 'number']);
        });

        Schema::create('poll_votes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('poll_id')->constrained('polls')->cascadeOnDelete();
            $table->foreignId('poll_option_id')->constrained('poll_options')->cascadeOnDelete();
            $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
            $table->dateTime('created_at');
            $table->unique(['poll_option_id', 'member_id']);
            $table->index(['poll_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('poll_votes');
        Schema::dropIfExists('poll_options');
        Schema::dropIfExists('polls');
    }
};
