<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reauth_grants', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 32);
            $table->string('subject', 64)->nullable();
            $table->string('factors', 64);
            $table->string('login_key', 64)->index();
            // Unix seconds from the app clock, so issue and claim compare on one clock.
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('used_at')->nullable();
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->index(['member_id', 'purpose']);
        });

        Schema::create('reauth_endings', function (Blueprint $table) {
            $table->string('login_key', 64)->primary();
            $table->foreignId('member_id')->index()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reauth_endings');
        Schema::dropIfExists('reauth_grants');
    }
};
