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

        if (! Schema::hasColumn('invite_links', 'without_email')) {
            Schema::table('invite_links', fn (Blueprint $table) => $table->boolean('without_email')->default(false));
        }

        // Nothing is written to these two before the migration is through, so one left half made is made anew.
        Schema::dropIfExists('password_pages');
        Schema::dropIfExists('password_codes');

        Schema::create('password_codes', function (Blueprint $table) {
            $table->foreignId('member_id')->primary()->constrained('members')->cascadeOnDelete();
            $table->string('code_hash', 64);
            $table->dateTime('created_at');
        });

        Schema::create('password_pages', function (Blueprint $table) {
            $table->foreignId('member_id')->primary()->constrained('members')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_pages');
        Schema::dropIfExists('password_codes');
        DB::table('invite_links')->where('without_email', true)->delete();
        Schema::table('invite_links', fn (Blueprint $table) => $table->dropColumn('without_email'));
        Schema::table('members', function (Blueprint $table) {
            $table->dropUnique(['login_id']);
            $table->dropColumn('login_id');
        });
    }
};
