<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Categories are a flat list, and nothing ever wrote a parent. */
return new class extends Migration
{
    private const INDEX = 'group_categories_parent_id_index';

    // Every step checks the schema first, so an interrupted run resumes where it stopped.
    public function up(): void
    {
        if ($this->hasForeignKey()) {
            Schema::table('group_categories', function (Blueprint $table) {
                $table->dropForeign(['parent_id']);
            });
        }

        // On SQLite alone 2026_09_11_000003 made one, and SQLite drops no column an index names.
        if (Schema::hasIndex('group_categories', self::INDEX)) {
            Schema::table('group_categories', function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }

        if (Schema::hasColumn('group_categories', 'parent_id')) {
            Schema::table('group_categories', function (Blueprint $table) {
                $table->dropColumn('parent_id');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('group_categories', 'parent_id')) {
            Schema::table('group_categories', function (Blueprint $table) {
                $table->foreignId('parent_id')->nullable();
            });
        }

        if (! $this->hasForeignKey()) {
            Schema::table('group_categories', function (Blueprint $table) {
                $table->foreign('parent_id')->references('id')->on('group_categories')->nullOnDelete();
            });
        }

        if (Schema::getConnection()->getDriverName() === 'sqlite' && ! Schema::hasIndex('group_categories', self::INDEX)) {
            Schema::table('group_categories', function (Blueprint $table) {
                $table->index('parent_id', self::INDEX);
            });
        }
    }

    private function hasForeignKey(): bool
    {
        return collect(Schema::getForeignKeys('group_categories'))->contains('columns', ['parent_id']);
    }
};
