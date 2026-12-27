<?php

use App\Support\Database\IdentifierCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('login_id', 32)->nullable()->collation(IdentifierCollation::for(DB::connection()));
            $table->unique('login_id');
        });

        Schema::table('invite_links', function (Blueprint $table) {
            $table->boolean('without_email')->default(false);
            $table->boolean('offers_help')->default(false);
        });

        Schema::create('password_codes', function (Blueprint $table) {
            $table->foreignId('member_id')->primary()->constrained('members')->cascadeOnDelete();
            $table->string('code_hash', 64);
            $table->dateTime('created_at');
        });

        Schema::create('password_helpers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('helper_id')->index()->constrained('members')->cascadeOnDelete();
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('created_at');
            $table->unique(['member_id', 'helper_id']);
        });

        Schema::create('password_help_requests', function (Blueprint $table) {
            $table->id();
            // Null for a login name nobody has, whose page looks the same.
            $table->foreignId('member_id')->nullable()->index()->constrained('members')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('digits', 6);
            $table->string('device')->nullable();
            $table->dateTime('created_at')->index();
            $table->foreignId('helper_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->boolean('by_operator')->default(false);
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
        Schema::dropIfExists('password_codes');
        DB::table('invite_links')->where('without_email', true)->delete();
        Schema::table('invite_links', fn (Blueprint $table) => $table->dropColumn(['without_email', 'offers_help']));
        Schema::table('members', function (Blueprint $table) {
            $table->dropUnique(['login_id']);
            $table->dropColumn('login_id');
        });
    }
};
