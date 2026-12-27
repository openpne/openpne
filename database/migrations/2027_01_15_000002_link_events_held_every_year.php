<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        if (! Schema::hasTable('group_event_series')) {
            Schema::create('group_event_series', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('group_id')->index()->constrained()->cascadeOnDelete();
                $table->timestamps();
            });
        }
        if (! Schema::hasColumn('group_events', 'group_event_series_id')) {
            Schema::table('group_events', function (Blueprint $table): void {
                $table->unsignedBigInteger('group_event_series_id')->nullable();
            });
        }
        if (! Schema::hasIndex('group_events', ['group_event_series_id'])) {
            Schema::table('group_events', function (Blueprint $table): void {
                $table->index('group_event_series_id');
            });
        }
        if (! collect(Schema::getForeignKeys('group_events'))->contains('columns', ['group_event_series_id'])) {
            Schema::table('group_events', function (Blueprint $table): void {
                $table->foreign('group_event_series_id')->references('id')->on('group_event_series')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('group_events', function (Blueprint $table): void {
            $table->dropForeign(['group_event_series_id']);
            $table->dropIndex(['group_event_series_id']);
            $table->dropColumn('group_event_series_id');
        });
        Schema::dropIfExists('group_event_series');
    }
};
