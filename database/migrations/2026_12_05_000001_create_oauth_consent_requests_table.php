<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_consent_requests', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->foreignId('member_id')->index()->constrained()->cascadeOnDelete();
            $table->string('login_key', 64);
            $table->string('digest', 64);
            $table->string('token_digest', 64);
            // Unix seconds from the app clock, like reauth_grants.
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('ended_at')->nullable();
            $table->string('outcome', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_consent_requests');
    }
};
