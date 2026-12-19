<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tables of their own rather than columns: adding a foreign key column makes SQLite rebuild `members`,
 * which drops its AI-account triggers (2026_08_15_000002).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_covers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained('members')->cascadeOnDelete();
            // Signed INT to match files.id.
            $table->integer('file_id');
            $table->datetimes();

            $table->index('file_id');
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
        });

        Schema::create('group_covers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->unique()->constrained('groups')->cascadeOnDelete();
            $table->integer('file_id');
            $table->datetimes();

            $table->index('file_id');
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_covers');
        Schema::dropIfExists('member_covers');
    }
};
