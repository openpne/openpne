<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array COLUMNS = ['refresh_token' => 'text', 'asked_at' => 'dateTime', 'stopped_at' => 'dateTime'];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $type) {
            // MySQL commits each by itself, so one stopped halfway goes on from there.
            if (! Schema::hasColumn('external_accounts', $name)) {
                Schema::table('external_accounts', static fn (Blueprint $table) => $table->{$type}($name)->nullable());
            }
        }
    }

    public function down(): void
    {
        Schema::table('external_accounts', static fn (Blueprint $table) => $table->dropColumn(array_keys(self::COLUMNS)));
    }
};
