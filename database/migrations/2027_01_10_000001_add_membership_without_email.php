<?php

use App\Support\Database\IdentifierCollation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        if (! Schema::hasColumn('members', 'login_id')) {
            Schema::table('members', function (Blueprint $table): void {
                $table->string('login_id', 32)->nullable()->collation(IdentifierCollation::for(DB::connection()));
            });
        }
        if (! Schema::hasIndex('members', ['login_id'], 'unique')) {
            Schema::table('members', fn (Blueprint $table) => $table->unique('login_id'));
        }

        foreach (['without_email', 'offers_help'] as $column) {
            if (! Schema::hasColumn('invite_links', $column)) {
                Schema::table('invite_links', fn (Blueprint $table) => $table->boolean($column)->default(false));
            }
        }

        // Nothing is written to these three before the migration is through, so one left half made is made anew.
        Schema::dropIfExists('password_help_requests');
        Schema::dropIfExists('password_helpers');
        Schema::dropIfExists('password_codes');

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
