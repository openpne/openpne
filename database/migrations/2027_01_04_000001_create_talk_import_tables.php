<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/talk-import.md. */
return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        // Referring tables first, so that a table left half made can go.
        if (! Schema::hasColumn('group_messages', 'imported_author_id')) {
            Schema::dropIfExists('imported_messages');
            Schema::dropIfExists('imported_authors');
            Schema::dropIfExists('talk_imports');

            Schema::create('talk_imports', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('group_id')->unique()->constrained('groups')->cascadeOnDelete();
                $table->string('source', 16);
                // SHA-256 of the conversation's own key in the service it came from.
                $table->char('origin', 64)->index();
                $table->datetimes();
            });
            Schema::create('imported_authors', function (Blueprint $table): void {
                $table->id();
                $table->string('source', 16);
                // SHA-256 of the author's own key there. A hash, since collations take some names for one.
                $table->char('origin', 64);
                $table->string('name');
                $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
                // Stays when the member withdraws, so that the old name does not come back.
                $table->dateTime('linked_at')->nullable();
                $table->datetimes();
                $table->unique(['source', 'origin']);
            });
            Schema::create('imported_messages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('talk_import_id')->constrained('talk_imports')->cascadeOnDelete();
                $table->char('origin', 64);
                // Null once the message was deleted here, so that importing again does not bring it back.
                $table->foreignId('group_message_id')->nullable()->index()->constrained('group_messages')->nullOnDelete();
                $table->unique(['talk_import_id', 'origin']);
            });
            // No foreign key: MySQL would copy the whole table to add one.
            Schema::table('group_messages', function (Blueprint $table): void {
                $table->unsignedBigInteger('imported_author_id')->nullable();
            });
        }
        if (! Schema::hasIndex('group_messages', ['imported_author_id'])) {
            Schema::table('group_messages', function (Blueprint $table): void {
                $table->index('imported_author_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('group_messages', function (Blueprint $table): void {
            $table->dropIndex(['imported_author_id']);
            $table->dropColumn('imported_author_id');
        });
        Schema::dropIfExists('imported_messages');
        Schema::dropIfExists('imported_authors');
        Schema::dropIfExists('talk_imports');
    }
};
