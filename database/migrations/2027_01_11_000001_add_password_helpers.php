<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        if (! Schema::hasColumn('password_codes', 'expires_at')) {
            Schema::table('password_codes', fn (Blueprint $table) => $table->dateTime('expires_at')->nullable());
        }

        // Nothing is written to these two before the migration is through, so one left half made is made anew.
        Schema::dropIfExists('password_help_requests');
        Schema::dropIfExists('password_helpers');

        Schema::create('password_helpers', function (Blueprint $table) {
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('helper_id')->index()->constrained('members')->cascadeOnDelete();
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('created_at');
            $table->primary(['member_id', 'helper_id']);
        });

        Schema::create('password_help_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('digits', 6);
            $table->string('device')->nullable();
            $table->dateTime('created_at')->index();
            $table->foreignId('helper_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('usable_at')->nullable();
            $table->dateTime('stopped_at')->nullable();
            $table->dateTime('used_at')->nullable();
            $table->dateTime('hold_ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_help_requests');
        Schema::dropIfExists('password_helpers');
        Schema::table('password_codes', fn (Blueprint $table) => $table->dropColumn('expires_at'));
    }
};
