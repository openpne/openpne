<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('second_factor_undos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->index()->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            // Exactly one of the two. No foreign key on the passkey: the link outlives it, for what was registered since.
            $table->unsignedBigInteger('passkey_id')->nullable();
            $table->unsignedInteger('mfa_setup_version')->nullable();
            $table->string('device')->nullable();
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('second_factor_undos');
    }
};
