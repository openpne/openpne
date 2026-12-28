<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nothing is written to it before the migration is through, so one left half made is made anew.
        Schema::dropIfExists('external_accounts');
        Schema::create('external_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->string('issuer');
            $table->string('issuer_hash', 64);
            $table->string('identity_hash', 64)->unique();
            $table->string('label')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('last_used_at')->nullable();
            $table->unique(['member_id', 'issuer_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_accounts');
    }
};
