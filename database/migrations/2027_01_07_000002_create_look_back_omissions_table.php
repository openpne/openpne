<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** See docs/internals/home-issues.md, "The year in review". */
return new class extends Migration
{
    public function up(): void
    {
        // A run that was cut off makes the table anew.
        Schema::dropIfExists('look_back_omissions');
        Schema::create('look_back_omissions', function (Blueprint $table): void {
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->primary(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('look_back_omissions');
    }
};
