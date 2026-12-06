<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The rows go uncopied: an administrator is a member holding the role (docs/internals/administrators.md, "The role"). */
return new class extends Migration
{
    /** What IdentifierCollation named when this was released, written out so a later change to it leaves this migration as it was. */
    private const IDENTIFIER_COLLATION = ['mysql' => 'utf8mb4_0900_as_ci', 'mariadb' => 'utf8mb4_uca1400_nopad_as_ci', 'sqlite' => 'NOCASE'];

    /** Read by openpne:setup, so a site that held administrators and no member is not taken for an empty database. */
    private const DROPPED_KEY = 'admin_users_rows_dropped_at';

    public function up(): void
    {
        if (Schema::hasTable('admin_users') && DB::table('admin_users')->exists()) {
            DB::table('sns_settings')->insertOrIgnore(['key' => self::DROPPED_KEY, 'value' => now('UTC')->toIso8601ZuluString()]);
            if (! DB::table('sns_settings')->where('key', self::DROPPED_KEY)->exists()) {
                throw new RuntimeException('The mark of the dropped administrators was not written; admin_users is left in place.');
            }
        }
        Schema::dropIfExists('admin_password_setup_tokens');
        Schema::dropIfExists('admin_sessions');
        Schema::dropIfExists('admin_users');
    }

    /** The tables come back empty, so the earlier migrations' down() still runs; the mark stays, as the rows do not come back. */
    public function down(): void
    {
        Schema::create('admin_users', function (Blueprint $table) {
            $table->id();
            $table->string('username', 64)->collation(self::IDENTIFIER_COLLATION[DB::getDriverName()] ?? null)->unique();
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
