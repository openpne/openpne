<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/importing.md. */
return new class extends Migration
{
    private const array POSTS = ['group_messages', 'group_topics', 'group_topic_comments'];

    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        // Referring tables first, so that a table left half made can go. The column below is added after them.
        if (! Schema::hasColumn(self::POSTS[0], 'imported_author_id')) {
            Schema::dropIfExists('imported_posts');
            Schema::dropIfExists('imported_authors');
            Schema::dropIfExists('imported_groups');

            Schema::create('imported_groups', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('group_id')->unique()->constrained('groups')->cascadeOnDelete();
                // The name of the service, as the file gives it.
                $table->string('source', 64);
                // SHA-256 of the service and the group's own id there.
                $table->char('origin', 64)->index();
                $table->datetimes();
            });
            Schema::create('imported_authors', function (Blueprint $table): void {
                $table->id();
                // SHA-256 of the service and the person's own id there. A hash, since collations take some ids for one.
                $table->char('origin', 64)->unique();
                $table->string('name');
                $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
                // Stays when the member withdraws, so that the old name does not come back.
                $table->dateTime('linked_at')->nullable();
                $table->datetimes();
            });
            Schema::create('imported_posts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('imported_group_id')->constrained('imported_groups')->cascadeOnDelete();
                // SHA-256 of the kind and the post's own id there.
                $table->char('origin', 64);
                // One of the three, by the kind; all null once the post was deleted here, so that importing again does not bring it back.
                $table->foreignId('group_message_id')->nullable()->index()->constrained('group_messages')->nullOnDelete();
                $table->foreignId('group_topic_id')->nullable()->index()->constrained('group_topics')->nullOnDelete();
                $table->foreignId('group_topic_comment_id')->nullable()->index()->constrained('group_topic_comments')->nullOnDelete();
                $table->unique(['imported_group_id', 'origin']);
            });
        }
        foreach (self::POSTS as $posts) {
            // No foreign key: MySQL would copy the whole table to add one.
            if (! Schema::hasColumn($posts, 'imported_author_id')) {
                Schema::table($posts, function (Blueprint $table): void {
                    $table->unsignedBigInteger('imported_author_id')->nullable();
                });
            }
            if (! Schema::hasIndex($posts, ['imported_author_id'])) {
                Schema::table($posts, function (Blueprint $table): void {
                    $table->index('imported_author_id');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::POSTS as $posts) {
            Schema::table($posts, function (Blueprint $table): void {
                $table->dropIndex(['imported_author_id']);
                $table->dropColumn('imported_author_id');
            });
        }
        Schema::dropIfExists('imported_posts');
        Schema::dropIfExists('imported_authors');
        Schema::dropIfExists('imported_groups');
    }
};
