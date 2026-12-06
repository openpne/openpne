<?php

use App\Support\Database\IdentifierCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The rows go uncopied: an administrator is a member holding the role (docs/internals/administrators.md, "The role"). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('admin_password_setup_tokens');
        Schema::dropIfExists('admin_sessions');
        Schema::dropIfExists('admin_users');
    }

    /** The tables come back empty in the shape the earlier migrations left, so their down() still runs. */
    public function down(): void
    {
        Schema::create('admin_users', function (Blueprint $table) {
            $table->id();
            $table->string('username', 64)->collation(IdentifierCollation::for(DB::connection()))->unique();
            $table->string('password')->nullable();
            $table->string('password_scheme', 32)->nullable();
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
            $table->rememberToken();
            $table->datetimes();
        });

        Schema::create('admin_sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('admin_password_setup_tokens', function (Blueprint $table) {
            $table->foreignId('admin_user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->unsignedBigInteger('expires_at');
            $table->dateTime('created_at')->nullable();
        });
    }
};
