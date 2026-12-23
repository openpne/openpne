<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('known_browsers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64);
            // The latest sign-in made from the browser, as reauth_endings names it.
            $table->string('login_key', 64);
            // Unix seconds from the app clock.
            $table->unsignedBigInteger('last_used_at')->index();
            $table->unique(['member_id', 'token_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('known_browsers');
    }
};
