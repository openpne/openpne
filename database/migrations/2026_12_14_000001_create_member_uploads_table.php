<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_uploads', function (Blueprint $table) {
            // Signed INT to match files.id.
            $table->integer('file_id')->primary();
            $table->timestamp('created_at')->nullable();
            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_uploads');
    }
};
