<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The unread count of the header is asked on every page, and read every message the member ever received
 * (docs/internals/direct-messages.md, "Two counts, two questions"). The columns are the ones it asks to be
 * null: SQLite picks the index with the most of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL finishes the index of a run that was cut off.
        if (Schema::hasIndex('direct_message_recipients', 'direct_message_recipients_unread_index')) {
            return;
        }
        Schema::table('direct_message_recipients', function (Blueprint $table): void {
            $table->index(['recipient_id', 'read_at', 'recipient_deleted_at', 'recipient_purged_at'], 'direct_message_recipients_unread_index');
        });
    }

    public function down(): void
    {
        Schema::table('direct_message_recipients', function (Blueprint $table): void {
            $table->dropIndex('direct_message_recipients_unread_index');
        });
    }
};
