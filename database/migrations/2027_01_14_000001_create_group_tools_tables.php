<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/group-tools.md. */
return new class extends Migration
{
    // A run that was cut off goes on from here: each step is looked for first.
    public function up(): void
    {
        Schema::dropIfExists('group_tool_records');
        Schema::dropIfExists('group_tools');
        Schema::create('group_tools', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_id')->index()->constrained('groups')->cascadeOnDelete();
            // The tool is the group's, so it stays when who placed it or last changed it withdraws.
            $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->foreignId('editor_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->string('name', 100);
            $table->mediumText('html');
            $table->mediumText('previous_html')->nullable();
            $table->dateTime('html_changed_at');
            // Which of the shipped ones it began as, and whether it is still that word for word.
            $table->string('sample', 40)->nullable();
            $table->boolean('is_as_shipped')->default(false);
            // Goes up with every write of a record, for a page that is open to ask whether anything is new.
            $table->unsignedBigInteger('records_version')->default(0);
            $table->datetimes();
        });
        Schema::create('group_tool_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_tool_id')->index()->constrained('group_tools')->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->index()->constrained('members')->nullOnDelete();
            $table->text('data');
            // What the site threw, where the record is a throw of dice: "6:3,5" is two dice of six sides.
            $table->string('roll', 100)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->datetimes();
        });
        if (! Schema::hasColumn('groups', 'tool_placement')) {
            Schema::table('groups', fn (Blueprint $table) => $table->unsignedTinyInteger('tool_placement')->default(1));
        }
    }

    public function down(): void
    {
        Schema::table('groups', fn (Blueprint $table) => $table->dropColumn('tool_placement'));
        Schema::dropIfExists('group_tool_records');
        Schema::dropIfExists('group_tools');
    }
};
