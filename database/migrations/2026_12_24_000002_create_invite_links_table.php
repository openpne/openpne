<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invite_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->index()->constrained('members')->cascadeOnDelete();
            // Not a hash: the member copies the link again from their list (docs/internals/security.md, "Invite links").
            $table->string('token', 40)->unique();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->dateTime('expires_at')->index();
            $table->dateTime('created_at');
        });

        Schema::table('registration_tokens', function (Blueprint $table) {
            // Cascades, so a link that is stopped takes the registrations begun through it along.
            $table->foreignId('invite_link_id')->nullable()->index()->constrained('invite_links')->cascadeOnDelete();
        });

        Schema::table('members', function (Blueprint $table) {
            // Not a foreign key: who invited a member stays on record after the inviter withdraws.
            $table->unsignedBigInteger('inviter_id')->nullable();
        });
    }

    public function down(): void
    {
        // The release before does not know their source and could not read the rows.
        DB::table('registration_tokens')->where('source', 'invite_link')->delete();

        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn('inviter_id');
        });

        Schema::table('registration_tokens', function (Blueprint $table) {
            $table->dropForeign(['invite_link_id']);
            // SQLite refuses to drop an indexed column.
            $table->dropIndex(['invite_link_id']);
            $table->dropColumn('invite_link_id');
        });

        Schema::dropIfExists('invite_links');
    }
};
