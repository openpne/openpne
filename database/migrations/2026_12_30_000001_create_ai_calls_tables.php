<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/ai-calls.md. */
return new class extends Migration
{
    // A run that was cut off goes on from here: the column is looked for first, and the tables are made anew.
    public function up(): void
    {
        if (! Schema::hasColumn('members', 'is_callable_by_ai')) {
            Schema::table('members', function (Blueprint $table) {
                // An AI account its owner also lets other AI accounts call.
                $table->boolean('is_callable_by_ai')->default(false);
            });
        }

        // The one that refers to the others first.
        Schema::dropIfExists('ai_call_deliveries');
        Schema::dropIfExists('ai_call_destinations');
        Schema::dropIfExists('ai_calls');
        Schema::create('ai_calls', function (Blueprint $table) {
            $table->id();
            // The AI account that was called.
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('caller_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->string('place', 32);
            $table->unsignedBigInteger('place_id');
            $table->unsignedBigInteger('group_id')->nullable();
            $table->unsignedBigInteger('comment_id')->nullable();
            // Why it was told to nobody; null for one that was.
            $table->string('held', 16)->nullable();
            $table->dateTime('created_at')->index();
            $table->index(['member_id', 'id']);
        });

        Schema::create('ai_call_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->index()->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->text('url');
            $table->text('secret');
            // What a subscription was asked for with: it ends when that connection or token does.
            $table->string('credential', 128)->nullable();
            $table->dateTime('expires_at')->nullable()->index();
            $table->dateTime('paused_at')->nullable();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->dateTime('failed_at')->nullable();
            $table->datetimes();
        });

        Schema::create('ai_call_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_call_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_call_destination_id')->index()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('delivered_at')->nullable();
            $table->dateTime('given_up_at')->nullable();
            // The answer in a word: an HTTP status, or what went wrong before there was one.
            $table->string('result', 32)->nullable();
            $table->unique(['ai_call_id', 'ai_call_destination_id'], 'ai_call_deliveries_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_call_deliveries');
        Schema::dropIfExists('ai_call_destinations');
        Schema::dropIfExists('ai_calls');
        Schema::table('members', fn (Blueprint $table) => $table->dropColumn('is_callable_by_ai'));
    }
};
